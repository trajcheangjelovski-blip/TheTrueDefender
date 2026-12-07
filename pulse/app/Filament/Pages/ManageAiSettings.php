<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class ManageAiSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'AI & Ads Settings';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.manage-ai-settings';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_settings') ?? false;
    }

    public ?array $data = [];

    /** Setting keys this page manages, with sensible defaults. */
    private const KEYS = [
        'openai_key' => null,
        'ai_base_url' => null,
        'ai_primary_url' => null,
        'local_ai_model' => null,
        'local_embedding_model' => null,
        'openai_model' => 'gpt-5.4-mini',
        // Separate models per responsibility (App\Support\AiModels).
        'research_model' => 'gpt-5.4',
        'research_reasoning_effort' => 'medium',
        'fact_check_model' => 'gpt-5.4',
        'fact_check_reasoning_effort' => 'medium',
        // Research & publication safeguards (all ON by default).
        'research_require_event_date' => true,
        'research_require_source_identity' => true,
        'research_check_latest_development' => true,
        'research_verify_event_identity' => true,
        'block_misleading_breaking' => true,
        'research_recheck_developing' => true,
        'research_top_candidates_only' => true,
        'openai_image_model' => 'dall-e-3',
        'ai_instructions' => null,
        'editorial_stance' => null,
        'ai_moderation_enabled' => true,
        'comment_rules' => null,
        'adsense_client' => null,
        'gsc_property' => null,
        'gsc_service_account' => null,
        'dedup_threshold' => '0.85',
        'ingest_max_age_hours' => '3',
        'min_publish_words' => '400',
        'publish_score_threshold' => '0',
        'daily_publish_cap' => '15',
        // Daily slots & per-section ranking (App\Support\DailyCap).
        'breaking_reserve_slots' => '2',
        'category_quotas' => \App\Support\DailyCap::DEFAULT_SLOTS,
        'section_score_bars' => \App\Support\DailyCap::DEFAULT_BARS,
        // Section pace & priority (App\Support\SectionPace).
        'urgent_score' => '90',
        'section_gap_hours' => \App\Support\SectionPace::DEFAULT_GAPS,
        'section_daily_max' => \App\Support\SectionPace::DEFAULT_MAX,
        'section_rank_bonus' => \App\Support\SectionPace::DEFAULT_BONUS,
        'category_reserve_release' => '20:00',
        'opinion_daily_count' => '1',
        'min_sources_to_publish' => '3',
        // Evidence-based source rules (App\Support\SourcePolicy).
        'single_source_enabled' => true,
        'reverify_minutes' => '10,30,60',
        'max_sources_per_post' => '4',
        'draft_expire_hours' => '6',
        'web_research_enabled' => true,
        'web_search_provider' => 'brave',
        'web_search_key' => null,
        'web_search_cx' => null,
        'searxng_url' => null,
        'social_x' => null,
        'social_facebook' => null,
        'social_youtube' => null,
        'social_truth' => null,
        'social_telegram' => null,
        'push_interval_hours' => '2',
        'resend_key' => null,
        'mail_host' => null,
        'mail_port' => '587',
        'mail_username' => null,
        'mail_password' => null,
        'mail_encryption' => 'tls',
        'mail_from_address' => 'news@thetruedefender.news',
        'mail_from_name' => 'TheTrueDefender',
        'digest_enabled' => false,
        // Article sections (App\Support\ArticleSections) — all OFF by default.
        'show_key_takeaways' => false,
        'show_our_take' => false,
        'show_sources_section' => false,
        'max_publish_age_hours' => '6',
    ];

    /** Keys stored as '1'/'0' and shown as toggles. */
    private const BOOLEANS = [
        'ai_moderation_enabled', 'digest_enabled', 'web_research_enabled',
        'show_key_takeaways', 'show_our_take', 'show_sources_section',
        'research_require_event_date', 'research_require_source_identity', 'research_check_latest_development',
        'research_verify_event_identity', 'block_misleading_breaking', 'research_recheck_developing', 'research_top_candidates_only',
        'single_source_enabled',
    ];

    public function mount(): void
    {
        $state = [];
        foreach (self::KEYS as $key => $default) {
            $state[$key] = Setting::get($key, $default);
        }
        foreach (self::BOOLEANS as $key) {
            $state[$key] = filter_var($state[$key], FILTER_VALIDATE_BOOL);
        }
        // Per-section maps are stored as JSON; the form edits one field per section.
        foreach (['category_quotas', 'section_score_bars', 'section_gap_hours', 'section_daily_max', 'section_rank_bonus'] as $key) {
            $saved = is_string($state[$key]) ? json_decode($state[$key], true) : $state[$key];
            $state[$key] = (is_array($saved) && $saved ? $saved : []) + self::KEYS[$key];
        }
        $this->form->fill($state);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Section::make('AI engine')
                ->description('Powers the AI news rewriting. OpenAI or a local OpenAI-compatible model (Ollama).')
                ->schema([
                    TextInput::make('openai_key')
                        ->label('API key')->password()->revealable()->autocomplete(false)
                        ->helperText('Stored securely. Leave blank to keep the pipeline in safe stub mode.'),
                    TextInput::make('ai_base_url')->label('AI server URL')
                        ->placeholder('https://api.openai.com/v1')
                        ->helperText(fn () => 'Any OpenAI-compatible server. Local model on this server: http://host.docker.internal:11434/v1 (no API key needed). In use: ' . \App\Support\AiEndpoint::base()),
                    TextInput::make('ai_primary_url')->label('Primary AI server (GPU PC)')
                        ->placeholder('http://100.x.x.x:11434/v1')
                        ->helperText(fn () => 'Optional. Used first while it answers and has the local model; otherwise the AI server URL above is used. Status: ' . (\App\Support\AiEndpoint::primary() === null ? 'not set' : (\App\Support\AiEndpoint::primaryUp(\App\Support\AiEndpoint::primary()) ? 'online, in use' : 'offline, using the fallback'))),
                    TextInput::make('local_ai_model')->label('Local model')
                        ->placeholder('qwen3.5:9b-q8_0')
                        ->helperText('Used for OpenAI model names when the AI server is local.'),
                    TextInput::make('local_embedding_model')->label('Local embedding model (duplicates)')
                        ->placeholder('qwen3-embedding:0.6b'),
                    TextInput::make('openai_model')->label('Article writing model')->placeholder('gpt-5.4-mini')
                        ->helperText(fn () => 'Writes and fixes articles (and small utility calls). In use: ' . \App\Support\AiModels::writer() . '. Keep the mini model — research and fact-checking have their own models below.'),
                    TextInput::make('openai_image_model')->label('Image model')->placeholder('dall-e-3'),
                    Textarea::make('ai_instructions')
                        ->label('Teach the AI (house style & rules)')
                        ->rows(6)
                        ->helperText('Editorial guidance added to every rewrite — tone, angle, do/don\'t, formatting. e.g. "Write in a confident, patriotic voice. Keep it factual. Never speculate." Article sections (Key Takeaways, Our Take, Sources) are controlled by the switches under "Article sections", not here.'),
                    Textarea::make('editorial_stance')
                        ->label('Editorial perspective (Opinion columns only)')
                        ->rows(3)
                        ->helperText('Point of view for the clearly-labeled Opinion columns (Opinion section) only. It is never used for news articles and never adds an "Our Take" section to them — that is the "Show Our Take" switch below, which is off. Factual premises stay accurate either way. e.g. "Conservative, pro-Constitution, skeptical of federal overreach." Leave blank for no fixed perspective.'),
                    TextInput::make('dedup_threshold')
                        ->label('Duplicate detection sensitivity')
                        ->numeric()->minValue(0.5)->maxValue(0.99)->step(0.01)
                        ->placeholder('0.85')
                        ->helperText('0.50–0.99. Stories from different feeds more similar than this are skipped as duplicates. Higher = stricter (fewer skips). Uses AI embeddings; falls back to title matching without an API key.'),
                    TextInput::make('ingest_max_age_hours')
                        ->label('Only import news newer than (hours)')
                        ->numeric()->minValue(0.5)->maxValue(72)->step(0.5)
                        ->placeholder('3')
                        ->helperText('Stories the source published longer ago than this are skipped, keeping the site fresh. e.g. 3 = only import articles from the last 3 hours.'),
                    TextInput::make('min_publish_words')
                        ->label('Minimum words to auto-publish')
                        ->numeric()->minValue(0)->maxValue(2000)->step(50)
                        ->placeholder('400')
                        ->helperText('Quality gate: articles shorter than this (or with no full source text) are held as DRAFTS instead of auto-published. Higher = stricter, fewer but deeper stories (better for AdSense). 0 disables the gate.'),
                    TextInput::make('publish_score_threshold')
                        ->label('Fallback score bar (0–100)')
                        ->numeric()->minValue(0)->maxValue(100)->step(1)
                        ->placeholder('0')
                        ->helperText('Only for feeds in a section WITHOUT its own bar under "Daily slots by section". Each section (Politics, US News, World, Story of Hope) is scored on its own scale against its own bar.'),
                ])->columns(2),

            Section::make('AI models & research')
                ->description('Brave Search → research model (analyses the coverage: event, dates, verified facts) → writing model → '
                    . 'fact-check model (independent check against the sources) → final freshness check → publish. Research and '
                    . 'fact-checking never fall back to another model: if a configured model is unavailable, the story is held and the error recorded.')
                ->schema([
                    TextInput::make('research_model')->label('Research model')->placeholder('gpt-5.4')
                        ->helperText(fn () => 'In use: ' . \App\Support\AiModels::research() . ' · reasoning: ' . (\App\Support\AiModels::researchEffort() ?? 'none')),
                    Select::make('research_reasoning_effort')->label('Research reasoning effort')
                        ->options(['none' => 'none', 'low' => 'low', 'medium' => 'medium (recommended)', 'high' => 'high'])->native(false),
                    TextInput::make('fact_check_model')->label('Fact-checking model')->placeholder('gpt-5.4')
                        ->helperText(fn () => 'In use: ' . \App\Support\AiModels::factCheck() . ' · reasoning: ' . (\App\Support\AiModels::factCheckEffort() ?? 'none')),
                    Select::make('fact_check_reasoning_effort')->label('Fact-check reasoning effort')
                        ->options(['none' => 'none', 'low' => 'low', 'medium' => 'medium (recommended)', 'high' => 'high'])->native(false),
                    Toggle::make('research_require_event_date')->label('Require event-date verification')
                        ->helperText('Hold a story when no source establishes when the event happened.'),
                    Toggle::make('research_require_source_identity')->label('Require source verification')
                        ->helperText('Drop sources that describe a different incident before writing.'),
                    Toggle::make('research_check_latest_development')->label('Check latest developments')
                        ->helperText('Hold "new" stories whose latest verified development is older than 2 days (max_development_age_days).'),
                    Toggle::make('research_verify_event_identity')->label('Verify event identity (duplicates)')
                        ->helperText('Skip a story when the same event (date, place, type) is already covered with no newer development.'),
                    Toggle::make('block_misleading_breaking')->label('Block misleading Breaking labels')
                        ->helperText('Remove "breaking" unless the research shows a recent development.'),
                    Toggle::make('research_recheck_developing')->label('Recheck developing stories before publication')
                        ->helperText('Live Brave check for newer coverage right before a developing story goes live; re-research if found.'),
                    Toggle::make('research_top_candidates_only')->label('Research only slot candidates (cost control)')
                        ->helperText('Spend research only on the best-ranked stories that can win today\'s open slots (+1 spare per section); breaking news always.'),
                    \Filament\Forms\Components\Placeholder::make('critical_errors_note')->label('Block critical factual errors')
                        ->content('Always on — enforced in code: a story with a critical fact-check finding can never publish.'),
                ])->columns(2),

            Section::make('Article sections')
                ->description('Optional sections in news articles. Enforced in code for every writer, rewrite, queue retry, '
                    . 'manual edit and on the article page — not just requested in the prompt. Research, fact-checking and '
                    . 'natural in-text attribution/links stay on regardless.')
                ->schema([
                    Toggle::make('show_key_takeaways')->label('Show Key Takeaways')
                        ->helperText('Off: the AI is not asked for takeaways, none are stored, and the summary box is never shown.'),
                    Toggle::make('show_our_take')->label('Show Our Take')
                        ->helperText('Off: news articles never contain an "Our Take" (or "Our View/Perspective") opinion section. Opinion columns are unaffected.'),
                    Toggle::make('show_sources_section')->label('Show Sources section')
                        ->helperText('Off: no standalone Sources/References/Bibliography list. Sources are still researched, verified and kept internally.'),
                    TextInput::make('max_publish_age_hours')
                        ->label('Do not publish stories older than (hours)')
                        ->numeric()->minValue(1)->maxValue(72)->step(1)
                        ->placeholder('6')
                        ->helperText('Measured from when the ORIGINAL outlet published the story (feed date or the article page, whichever is earlier — never an "updated" date). Older stories are held, not published.'),
                ])->columns(2),

            Section::make('Publishing & Daily Volume')
                ->description('Controls how many stories publish per day and which go out immediately vs. wait in the '
                    . 'queue. Fewer, stronger, multi-source posts is the goal — quality over volume.')
                ->schema([
                    TextInput::make('daily_publish_cap')
                        ->label('Max news posts per day')
                        ->numeric()->minValue(0)->maxValue(100)->step(1)
                        ->placeholder('15')
                        ->helperText('Hard ceiling on news posts per day, all sections and breaking news together (Opinion is counted separately). Should equal the section slots + breaking slots below. 0 = unlimited (not recommended).'),
                    TextInput::make('min_sources_to_publish')
                        ->label('Minimum sources to publish')
                        ->numeric()->minValue(1)->maxValue(10)->step(1)
                        ->placeholder('3')
                        ->helperText('A story may not publish until it has at least this many distinct sources (gathered by open-web research). 3 is recommended. 1 = allow single-source (not recommended for AdSense).'),
                    Toggle::make('single_source_enabled')
                        ->label('Allow single-source stories from official and established outlets')
                        ->helperText('One official source (government, courts, police) or one established outlet (AP, Reuters, Fox News, NY Post, CBS…) is enough; '
                            . 'the article attributes every claim to it and is still fact-checked. Unconfirmed accusations, anonymous sources and '
                            . 'private people go to manual review instead. Other sources still need the minimum above.'),
                    TextInput::make('reverify_minutes')
                        ->label('Free source re-checks (minutes)')
                        ->placeholder('10,30,60')
                        ->regex('/^\s*\d+(\s*,\s*\d+)*\s*$/')
                        ->helperText('A story held for another source is re-checked with a web search (no AI) after each of these waits. A new source sends it back to the AI; after the last check it is skipped.'),
                    TextInput::make('max_sources_per_post')
                        ->label('Maximum sources to gather')
                        ->numeric()->minValue(1)->maxValue(12)->step(1)
                        ->placeholder('4')
                        ->helperText('Upper bound on how many outlets the research step pulls per story (cost control).'),
                    TextInput::make('draft_expire_hours')
                        ->label('Delete unpublished drafts after (hours)')
                        ->numeric()->minValue(1)->maxValue(48)->step(1)
                        ->placeholder('6')
                        ->helperText('Auto-ingested drafts that haven\'t been published within this many hours are deleted (news goes stale, so drafts don\'t pile up). Checked every ~30 min. Your own manual drafts are never auto-deleted.'),
                ])->columns(2),

            Section::make('Daily slots by section')
                ->description('Each section\'s stories are scored on that section\'s own scale and must reach its bar. '
                    . 'The posts/day slots and the release time apply only when a daily cap is set; with no cap, the order and '
                    . 'pace come from "Section pace & priority" below.')
                ->schema([
                    TextInput::make('category_quotas.politics')->label('Politics — posts/day')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_score_bars.politics')->label('Politics — score bar')->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('category_quotas.us-news')->label('US News — posts/day')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_score_bars.us-news')->label('US News — score bar')->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('category_quotas.world')->label('World — posts/day')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_score_bars.world')->label('World — score bar')->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('category_quotas.story-of-hope')->label('Story of Hope — posts/day')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_score_bars.story-of-hope')->label('Story of Hope — score bar')->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('breaking_reserve_slots')
                        ->label('Breaking news — slots/day')
                        ->numeric()->minValue(0)->maxValue(10)->step(1)
                        ->helperText('Held for breaking stories from any section; breaking news also skips pacing.'),
                    TextInput::make('category_reserve_release')
                        ->label('Release unused slots at (New York time)')
                        ->placeholder('20:00')
                        ->regex('/^\d{1,2}:\d{2}$/')
                        ->helperText('HH:MM. After this, any unused section or breaking slot goes to the best story from any section.'),
                    TextInput::make('opinion_daily_count')
                        ->label('Opinion columns per day')
                        ->numeric()->minValue(0)->maxValue(5)->step(1)
                        ->helperText('Counted separately — never uses a news slot.'),
                ])->columns(2),

            Section::make('Section pace & priority')
                ->description('Viral stories (scored at or above the viral score) go first, in the order of the section bonuses '
                    . '(Politics, US News, World, Story of Hope); every other story is ranked by its score + its section bonus. '
                    . 'A section with hours between posts publishes at most once per that many hours (viral stories skip the wait); '
                    . 'the daily maximum applies to every story. 0 = no wait / no limit.')
                ->schema([
                    TextInput::make('urgent_score')->label('Viral score (goes first, skips the wait)')->numeric()->minValue(50)->maxValue(100)->step(1),
                    TextInput::make('section_gap_hours.politics')->label('Politics — hours between posts')->numeric()->minValue(0)->maxValue(24),
                    TextInput::make('section_daily_max.politics')->label('Politics — max posts/day')->numeric()->minValue(0)->maxValue(50),
                    TextInput::make('section_rank_bonus.politics')->label('Politics — rank bonus')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_gap_hours.us-news')->label('US News — hours between posts')->numeric()->minValue(0)->maxValue(24),
                    TextInput::make('section_daily_max.us-news')->label('US News — max posts/day')->numeric()->minValue(0)->maxValue(50),
                    TextInput::make('section_rank_bonus.us-news')->label('US News — rank bonus')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_gap_hours.world')->label('World — hours between posts')->numeric()->minValue(0)->maxValue(24),
                    TextInput::make('section_daily_max.world')->label('World — max posts/day')->numeric()->minValue(0)->maxValue(50),
                    TextInput::make('section_rank_bonus.world')->label('World — rank bonus')->numeric()->minValue(0)->maxValue(30),
                    TextInput::make('section_gap_hours.story-of-hope')->label('Story of Hope — hours between posts')->numeric()->minValue(0)->maxValue(24),
                    TextInput::make('section_daily_max.story-of-hope')->label('Story of Hope — max posts/day')->numeric()->minValue(0)->maxValue(50),
                    TextInput::make('section_rank_bonus.story-of-hope')->label('Story of Hope — rank bonus')->numeric()->minValue(0)->maxValue(30),
                ])->columns(3),

            Section::make('Open-Web Research')
                ->description('Let the AI search the open web for OTHER outlets covering a story and synthesize their '
                    . 'reporting into the article — turning single-feed rewrites into multi-source, less-derivative pieces. '
                    . 'Breaking stories are researched immediately before publishing (so a single-source bombshell is '
                    . 'cross-checked first); other stories are researched shortly after. Needs a search API key. '
                    . 'Brave Search has a free tier that easily covers this (~1 search per published story).')
                ->schema([
                    Toggle::make('web_research_enabled')
                        ->label('Enable open-web research')
                        ->helperText('When on AND a key is set below, new stories are enriched with other outlets\' coverage.'),
                    Select::make('web_search_provider')
                        ->label('Search provider')
                        ->options(['brave' => 'Brave Search', 'google' => 'Google Programmable Search'])
                        ->default('brave')->native(false),
                    TextInput::make('web_search_key')
                        ->label('Search API key')->password()->revealable()->autocomplete(false)
                        ->helperText('Brave: your Subscription Token from api.search.brave.com. Google: your API key.'),
                    TextInput::make('web_search_cx')
                        ->label('Google search-engine ID (cx)')->autocomplete(false)
                        ->placeholder('Only for Google Programmable Search')
                        ->helperText('Leave blank for Brave.'),
                    TextInput::make('searxng_url')
                        ->label('Self-hosted SearXNG URL (free, tried first)')->autocomplete(false)
                        ->placeholder('http://host.docker.internal:8888')
                        ->helperText('Optional. Every search goes here first; the provider above is used only when SearXNG returns nothing. Leave blank to use the provider only.'),
                ])->columns(2),

            Section::make('Learned Hook Guide (automatic)')
                ->description('Updated weekly from your best-performing headlines (by click-through rate once '
                    . 'enough click data exists, otherwise by views). The article writer follows this automatically.')
                ->collapsed()
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('learned_style_guide_view')
                        ->hiddenLabel()
                        ->content(function () {
                            $guide = \App\Models\Setting::get('learned_style_guide');
                            if (blank($guide)) {
                                return new \Illuminate\Support\HtmlString('<em style="color:#9ca3af">Not generated yet — it builds automatically each week.</em>');
                            }
                            $signal = \App\Models\Setting::get('learned_style_signal', 'views');
                            $at = \App\Models\Setting::get('learned_style_at', '');
                            return new \Illuminate\Support\HtmlString(
                                '<div style="font-size:.8rem;color:#9ca3af;margin-bottom:8px">Based on <strong>' . e($signal) . '</strong>'
                                . ($at ? ' · updated ' . e($at) : '') . '</div>'
                                . '<div style="white-space:pre-wrap;line-height:1.6">' . e($guide) . '</div>'
                            );
                        }),
                ]),

            Section::make('Comment Moderation (AI)')
                ->description('When on, the AI reads each new comment against the rules: clean comments go live instantly, '
                    . 'clear violations are hidden, and borderline ones are held for your approval. If the AI is unavailable, '
                    . 'comments wait for manual approval.')
                ->schema([
                    Toggle::make('ai_moderation_enabled')->label('Auto-moderate comments with AI'),
                    Textarea::make('comment_rules')
                        ->label('Extra comment rules (optional)')
                        ->rows(4)
                        ->helperText('Added to the built-in rules (no hate/harassment/spam/explicit/illegal). '
                            . 'e.g. "No off-topic election-fraud claims. Keep it about the article. English only."'),
                ]),

            Section::make('Web Push Notifications')
                ->description('To avoid spamming subscribers, the site sends at most ONE push per interval, '
                    . 'choosing the most important recent story (Breaking → Top Story → Trending → newest).')
                ->schema([
                    TextInput::make('push_interval_hours')
                        ->label('Minimum hours between notifications')
                        ->numeric()->minValue(0.25)->maxValue(72)->step('0.25')->placeholder('2')
                        ->helperText('e.g. 2 = at most one push every 2 hours. Lower = more frequent.'),
                ]),

            Section::make('Email (Newsletter & Notifications)')
                ->description('Sends the daily digest and comment-reply notifications. '
                    . 'Easiest: paste a Resend API key below. Or use any SMTP provider '
                    . '(Postmark, Amazon SES, Mailgun, or your host\'s SMTP). '
                    . 'Leave everything blank and no email is sent.')
                ->schema([
                    Toggle::make('digest_enabled')
                        ->label('Send the daily "Top stories" digest to subscribers')
                        ->columnSpanFull(),
                    TextInput::make('resend_key')
                        ->label('Resend API key')
                        ->password()->revealable()->autocomplete(false)
                        ->placeholder('re_xxxxxxxxxxxxxxxxxxxx')
                        ->columnSpanFull()
                        ->helperText(new \Illuminate\Support\HtmlString(
                            'Recommended. Get it at <strong>resend.com → API Keys</strong>, then verify your '
                            . 'sending domain under <strong>Domains</strong> so the From address below is allowed. '
                            . 'When set, this takes priority over the SMTP fields.'
                        )),
                    TextInput::make('mail_host')->label('SMTP host')->placeholder('smtp.resend.com')
                        ->helperText('Only needed if you are NOT using the Resend API key above.'),
                    TextInput::make('mail_port')->label('SMTP port')->numeric()->placeholder('587'),
                    TextInput::make('mail_username')->label('SMTP username')->autocomplete(false),
                    TextInput::make('mail_password')->label('SMTP password / API key')->password()->revealable()->autocomplete(false),
                    TextInput::make('mail_encryption')->label('Encryption')->placeholder('tls'),
                    TextInput::make('mail_from_address')->label('From address')->email()->placeholder('news@thetruedefender.news'),
                    TextInput::make('mail_from_name')->label('From name')->placeholder('TheTrueDefender'),
                ])->columns(2),

            Section::make('Social Media Links (footer)')
                ->description('Your profile URLs. These power the social icons in the site footer. Leave blank to hide an icon.')
                ->schema([
                    TextInput::make('social_x')->label('X (Twitter)')->url()->placeholder('https://x.com/yourhandle'),
                    TextInput::make('social_facebook')->label('Facebook')->url()->placeholder('https://facebook.com/yourpage'),
                    TextInput::make('social_youtube')->label('YouTube')->url()->placeholder('https://youtube.com/@yourchannel'),
                    TextInput::make('social_truth')->label('Truth Social')->url()->placeholder('https://truthsocial.com/@yourhandle'),
                    TextInput::make('social_telegram')->label('Telegram')->url()->placeholder('https://t.me/yourchannel'),
                ])->columns(2),

            Section::make('Google AdSense')
                ->description('Global publisher ID. Manage individual ad positions under Ads → Ad Placements.')
                ->schema([
                    TextInput::make('adsense_client')
                        ->label('Publisher ID')
                        ->placeholder('ca-pub-XXXXXXXXXXXXXXXX'),
                ]),

            Section::make('Google Search Console')
                ->description('Powers real ranking data (avg position, clicks, impressions) shown per post & page. '
                    . 'Create a service account, paste its JSON key here, then add the service account email as a '
                    . 'user of your Search Console property. Pulled daily; run "php artisan seo:pull-rankings" to sync now.')
                ->schema([
                    TextInput::make('gsc_property')
                        ->label('Property')
                        ->placeholder('sc-domain:thetruedefender.com')
                        ->helperText('Domain property: sc-domain:yourdomain.com — or a URL-prefix property: https://yourdomain.com/'),
                    Textarea::make('gsc_service_account')
                        ->label('Service account JSON key')
                        ->rows(4)
                        ->autocomplete(false)
                        ->helperText('Paste the entire downloaded JSON. Stored in settings; leave blank to disable ranking sync.'),
                ]),


        ])->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        // Validate the three models against the API key's model list before saving.
        \Illuminate\Support\Facades\Cache::forget('openai-models');
        foreach (['openai_model' => 'Article writing', 'research_model' => 'Research', 'fact_check_model' => 'Fact-checking'] as $key => $label) {
            $model = trim((string) ($state[$key] ?? ''));
            if ($model !== '' && ! \App\Support\AiModels::available($model)) {
                Notification::make()->title("{$label} model \"{$model}\" is not available to this API key — nothing was saved.")->danger()->send();

                return;
            }
        }

        foreach ($state as $key => $value) {
            // Store booleans as '1'/'0' — an empty string would make Setting::get
            // fall back to the default, so a disabled toggle wouldn't stick.
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            if (is_array($value)) {
                $value = json_encode(array_map(fn ($n) => max(0, (int) $n), $value));
            }
            Setting::put($key, $value);
        }

        Notification::make()->title('Settings saved')->success()->send();
    }
}
