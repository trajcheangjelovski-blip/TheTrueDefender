<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Services\OpenAiEditor;
use App\Services\WebResearcher;
use App\Support\AiModels;
use App\Support\EditorBudget;
use App\Support\EditorPriority;
use App\Support\EditorSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Admin → Settings → OpenAI Editor. Every editor setting, stored in the settings table and effective at once
 * (no SSH, restart or .env edit). The API key is the editor's own, stored encrypted, shown only masked, and
 * replaced or removed here; .env (PULSE_OPENAI_EDITOR_KEY) is used only when no key is saved.
 */
class ManageOpenAiEditor extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'OpenAI Editor';

    protected static ?string $title = 'OpenAI Editor';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.manage-openai-editor';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_settings') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'openai_editor_enabled' => EditorSettings::enabled(),
            'new_key' => '',
            'openai_editor_articles_per_day' => EditorSettings::expectedArticlesPerDay(),
            'openai_editor_strategy' => EditorSettings::strategy(),
            'openai_editor_first_model' => EditorSettings::firstModel(),
            'openai_editor_model' => EditorSettings::model(),
            'openai_editor_monthly_usd' => EditorSettings::monthlyLimit(),
            'openai_editor_research' => EditorSettings::researchEnabled(),
            'openai_editor_max_searches' => (string) EditorSettings::maxSearches(),
            'openai_editor_max_calls' => (string) EditorSettings::maxCalls(),
            'openai_editor_priority_mode' => EditorSettings::priorityMode(),
            'openai_editor_fallback' => EditorSettings::fallback(),
            'openai_editor_improvements' => EditorSettings::improvements(),
            'openai_editor_can_block' => EditorSettings::canBlock(),
            'openai_editor_local_recheck' => EditorSettings::localRecheck(),
            'openai_editor_detailed_log' => EditorSettings::detailedLog(),
            'openai_editor_reasoning' => EditorSettings::reasoning() ?? 'low',
            'openai_editor_first_reasoning' => EditorSettings::firstReasoning(),
            'openai_editor_flex' => EditorSettings::flex(),
            'openai_editor_cooldown_minutes' => EditorSettings::cooldownMinutes(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Section::make('OpenAI editor')
                ->description('After your local model (Ollama) writes and fact-checks an article, the OpenAI editor reviews it against the '
                    . 'sources: it approves it, corrects it (every factual change proven by a source quote), asks for up to two SearXNG '
                    . 'searches, or holds it. Ollama stays the writer: if OpenAI is unavailable or the budget is spent, articles carry on without it.')
                ->schema([
                    Toggle::make('openai_editor_enabled')->label('Enable the OpenAI editor')->columnSpanFull(),
                    Placeholder::make('key_status')->label('API key')
                        ->content(fn () => match (EditorSettings::keySource()) {
                            'admin' => 'Saved (encrypted): ' . EditorSettings::maskedKey(),
                            'env' => 'From the server .env: ' . EditorSettings::maskedKey(),
                            default => 'No key: the editor is skipped.',
                        }),
                    TextInput::make('new_key')->label('New API key')->password()->autocomplete('new-password')
                        ->placeholder('Leave blank to keep the current key')
                        ->helperText('Used only by the OpenAI editor, never by Ollama or other AI settings. Stored encrypted; after saving only the last 4 characters are shown.'),
                    Select::make('openai_editor_strategy')->label('How articles are checked')->native(false)
                        ->options(EditorSettings::STRATEGIES)->live()
                        ->helperText('Recommended: every article gets a cheap first check, and the main model looks again only where the first check is unsure, with money kept aside so the first check covers the whole month.')
                        ->columnSpanFull(),
                    Select::make('openai_editor_first_model')->label('First check (every article)')->native(false)
                        ->options($this->modelOptions())
                        ->visible(fn (callable $get) => $get('openai_editor_strategy') === 'cascade')
                        ->helperText('gpt-5.4-mini recommended (about a third of the price).'),
                    Select::make('openai_editor_model')->label(fn (callable $get) => $get('openai_editor_strategy') === 'cascade' ? 'Second opinion (where the first check is unsure)' : 'Model')->native(false)
                        ->options($this->modelOptions())
                        ->helperText('gpt-5.4 recommended. Models are never changed automatically.'),
                    Select::make('openai_editor_first_reasoning')->label('First check: thinking before answering')->native(false)
                        ->options(['none' => 'none (cheapest: about half the cost of a first check)', 'low' => 'low (recommended)', 'medium' => 'medium'])
                        ->visible(fn (callable $get) => $get('openai_editor_strategy') === 'cascade')
                        ->helperText('Thinking is billed as output. "none" is cheapest but catches fewer subtle errors; the second opinion still reviews whatever the first check is unsure about.'),
                    Select::make('openai_editor_reasoning')->label(fn (callable $get) => $get('openai_editor_strategy') === 'cascade' ? 'Second opinion: thinking before answering' : 'Reasoning effort')->native(false)
                        ->options(['none' => 'none (cheapest)', 'low' => 'low (recommended)', 'medium' => 'medium', 'high' => 'high']),
                ])->columns(2),

            Section::make('Budget')
                ->schema([
                    TextInput::make('openai_editor_monthly_usd')->label('Monthly spending limit (USD)')
                        ->numeric()->minValue(0)->maxValue(1000)->step('0.5')->required()
                        ->helperText('Hard limit: every call reserves its worst case first, so the month never goes over. Never raised automatically.'),
                    Placeholder::make('spend')->label('This month')
                        ->content(fn () => sprintf('$%.2f spent · $%.2f reserved for calls in progress · $%.2f remaining of $%.2f',
                            EditorBudget::charged(), max(0, EditorBudget::spent() - EditorBudget::charged()), EditorBudget::remaining(), EditorBudget::limit())),
                    Placeholder::make('projection')->label('Projection')
                        ->content(fn () => EditorSettings::strategy() === 'cascade'
                            ? sprintf('At this month\'s pace: $%.2f by month end · kept aside so the first check covers every article until month end: $%.2f (%.1f articles/day × $%.4f each) · available for second opinions now: $%.2f',
                                EditorPriority::projectedMonthEnd(), EditorPriority::monthReserve(), EditorPriority::articlesPerDay(), EditorPriority::firstReviewUsd(),
                                max(0, EditorBudget::limit() - EditorBudget::spent() - EditorPriority::monthReserve()))
                            : sprintf('At this month\'s pace: $%.2f by month end · reviewing every article: $%.2f (%.1f articles/day × $%.3f per review)',
                                EditorPriority::projectedMonthEnd(), EditorPriority::projectedMonthEnd(true), EditorPriority::articlesPerDay(), EditorPriority::averageReviewUsd())),
                    TextInput::make('openai_editor_articles_per_day')->label('Articles per day (for budget planning)')
                        ->numeric()->minValue(0)->maxValue(1000)
                        ->placeholder(fn () => 'Automatic: ' . EditorPriority::articlesPerDay() . ' (median of recent publishing days)')
                        ->helperText('Leave blank to measure it automatically; days with almost no articles (local AI off) are ignored.'),
                    Select::make('openai_editor_priority_mode')->label('Which articles to review')->native(false)
                        ->options(EditorSettings::PRIORITY_MODES)
                        ->helperText('Priority: breaking, politics and government, courts, elections, money, allegations, conflicting evidence, a shaky local fact-check, many dates and figures.'),
                    Toggle::make('openai_editor_flex')->label('Use the half-price Flex tier')
                        ->helperText('Only if your account offers Flex for this model. Slower; a refused request is not billed and the article carries on locally.'),
                ])->columns(2),

            Section::make('Research and fallback')
                ->schema([
                    Toggle::make('openai_editor_research')->label('Allow additional SearXNG research')
                        ->helperText(fn () => 'The editor may ask for searches; Laravel runs them on your SearXNG only (never a paid search) and sends back readable passages. SearXNG: ' . app(WebResearcher::class)->searxngStatus()),
                    Select::make('openai_editor_max_searches')->label('Additional searches per article')->native(false)
                        ->options(['0' => '0', '1' => '1', '2' => '2 (default)']),
                    Select::make('openai_editor_max_calls')->label('OpenAI calls per article')->native(false)
                        ->options(['1' => '1 (no follow-up review)', '2' => '2 (default: review again after research)']),
                    Select::make('openai_editor_fallback')->label('When OpenAI cannot review an article')->native(false)
                        ->options(EditorSettings::FALLBACKS)
                        ->helperText('Applies before OpenAI raised any concern. A concern it raised but could not settle always goes back to Ollama for re-verification and is never published as is.'),
                    TextInput::make('openai_editor_cooldown_minutes')->label('Pause after an OpenAI failure (minutes)')
                        ->numeric()->minValue(1)->maxValue(1440)
                        ->helperText(fn () => ($c = Cache::get(OpenAiEditor::COOLDOWN_KEY)) ? 'Paused now until ' . $c['until'] . ' (' . $c['why'] . ')' : 'Not paused. Resumes automatically after the pause or at the monthly reset.'),
                    Toggle::make('openai_editor_improvements')->label('Allow targeted writing improvements')
                        ->helperText('Headline, opening, grammar, clarity, SEO and social text. They may not add facts, numbers, names or quotes (checked in code).'),
                    Toggle::make('openai_editor_can_block')->label('Let OpenAI stop articles')
                        ->helperText('Off (recommended): OpenAI only improves articles the local check passed. A correction is used when the local re-check passes it; '
                            . 'a concern it cannot settle is recorded on the article and in the monitor, and the article is published as checked locally. '
                            . 'On: a concern sends the article back for a rewrite and can hold it for manual review.'),
                    Toggle::make('openai_editor_local_recheck')->label('Re-check corrected articles with Ollama')
                        ->helperText('Off (recommended): OpenAI\'s corrections are used as soon as code has matched each one to a source quote. '
                            . 'On: Ollama fact-checks the corrected article again first (3-8 minutes more per corrected article).'),
                    Toggle::make('openai_editor_detailed_log')->label('Detailed editorial logging'),
                ])->columns(2),
        ])->statePath('data');
    }

    private function modelOptions(): array
    {
        return array_combine(EditorSettings::MODELS, array_map(fn ($m) => $m . ' — $' . AiModels::price($m)[0] . ' in / $' . AiModels::price($m)[2] . ' out per 1M tokens', EditorSettings::MODELS));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')->label('Test API connection')->icon('heroicon-o-signal')
                ->action(fn () => $this->testConnection()),
            Action::make('removeKey')->label('Remove saved key')->icon('heroicon-o-trash')->color('danger')
                ->visible(fn () => EditorSettings::keySource() === 'admin')
                ->requiresConfirmation()->modalDescription('The encrypted key is deleted. The .env key (if any) is used instead; without one the editor is skipped.')
                ->action(function () {
                    EditorSettings::storeKey(null);
                    Notification::make()->title('Saved key removed')->success()->send();
                }),
            Action::make('resume')->label('Resume now')->icon('heroicon-o-play')
                ->visible(fn () => Cache::has(OpenAiEditor::COOLDOWN_KEY))
                ->action(function () {
                    Cache::forget(OpenAiEditor::COOLDOWN_KEY);
                    Notification::make()->title('The OpenAI editor is no longer paused')->success()->send();
                }),
            Action::make('monitor')->label('Editorial monitor')->icon('heroicon-o-chart-bar')->color('gray')
                ->url(fn () => \App\Filament\Resources\EditorReviewResource::getUrl()),
        ];
    }

    /** One free request (the model's details), never a completion. The key is never shown or logged. */
    public function testConnection(): void
    {
        $key = trim((string) ($this->data['new_key'] ?? '')) ?: EditorSettings::key();
        if (blank($key)) {
            Notification::make()->title('No API key to test')->warning()->send();

            return;
        }
        $models = [(string) ($this->data['openai_editor_model'] ?? EditorSettings::model())];
        if (($this->data['openai_editor_strategy'] ?? EditorSettings::strategy()) === 'cascade') {
            array_unshift($models, (string) ($this->data['openai_editor_first_model'] ?? EditorSettings::firstModel()));
        }
        foreach (array_unique($models) as $model) {
            if (! $this->testModel($key, $model)) {
                return;   // a rejected key fails the same way for every model
            }
        }
    }

    private function testModel(string $key, string $model): bool
    {
        try {
            $r = Http::withToken($key)->timeout(15)->acceptJson()->withOptions(['allow_redirects' => false])
                ->get(\App\Support\AiEndpoint::OPENAI . '/models/' . rawurlencode($model));
            [$title, $ok] = match (true) {
                $r->successful() => ["Connected: {$model} is available to this key", true],
                $r->status() === 401 => ['The key was rejected (invalid or revoked)', false],
                $r->status() === 404 => ["{$model} is not available to this key", false],
                $r->status() === 429 => ['Rate limit or no remaining balance (HTTP 429)', false],
                default => ['OpenAI answered HTTP ' . $r->status(), false],
            };
        } catch (\Throwable) {
            [$title, $ok] = ['Could not reach OpenAI (network or timeout)', false];
        }
        Notification::make()->title($title)->{$ok ? 'success' : 'danger'}()->send();

        return $ok;
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $models = [$state['openai_editor_model'], $state['openai_editor_first_model'] ?? EditorSettings::firstModel()];
        if (array_diff($models, EditorSettings::MODELS) || in_array(null, array_map(fn ($m) => AiModels::price($m), $models), true)) {
            Notification::make()->title('Choose a model with a known price, so its spending can be limited.')->danger()->send();

            return;
        }
        if (filled($state['new_key'] ?? null)) {
            EditorSettings::storeKey($state['new_key']);
        }
        unset($state['new_key']);
        foreach ($state as $key => $value) {
            Setting::put($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        }
        $this->data['new_key'] = '';
        Notification::make()->title('OpenAI editor settings saved')->body('They apply to the next article; no restart needed.')->success()->send();
    }
}
