<?php

namespace App\Filament\Resources\EditorReviewResource\Widgets;

use App\Models\EditorLedgerEntry;
use App\Models\EditorReview;
use App\Models\Post;
use App\Services\OpenAiEditor;
use App\Services\WebResearcher;
use App\Support\EditorBudget;
use App\Support\EditorPriority;
use App\Support\EditorSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/** This month's OpenAI editor figures, at the top of the monitor (not on the main dashboard). */
class EditorMonitorStats extends StatsOverviewWidget
{
    protected static bool $isDiscovered = false;

    protected static ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $from = now()->utc()->startOfMonth();
        $rows = EditorReview::query()->where('created_at', '>=', $from);
        $by = (clone $rows)->selectRaw('outcome, count(*) as n')->groupBy('outcome')->pluck('n', 'outcome');
        $reviewed = (int) (clone $rows)->where('calls', '>', 0)->count();
        $researched = (int) (clone $rows)->where('searches', '>', 0)->count();
        $searches = (int) (clone $rows)->sum('searches');
        $tokensIn = (int) EditorLedgerEntry::query()->where('month', EditorBudget::month())->sum('prompt_tokens');
        $tokensOut = (int) EditorLedgerEntry::query()->where('month', EditorBudget::month())->sum('completion_tokens');
        $published = Post::query()->where('status', 'published')->where('published_at', '>=', $from)->count();
        $publishedReviewed = Post::query()->where('status', 'published')->where('published_at', '>=', $from)
            ->whereIn('id', EditorReview::query()->where('calls', '>', 0)->select('post_id'))->count();
        $avg = $reviewed ? (float) (clone $rows)->where('calls', '>', 0)->avg('usd') : 0.0;
        $cool = Cache::get(OpenAiEditor::COOLDOWN_KEY);
        $byModel = EditorLedgerEntry::query()->where('month', EditorBudget::month())->where('status', 'charged')
            ->selectRaw('model, sum(charged_usd) as usd')->groupBy('model')->pluck('usd', 'model');
        $seconds = (int) (clone $rows)->whereNotNull('second_opinion')->where('calls', '>', 1)->count();

        return [
            Stat::make('Spend by model', $byModel->isEmpty() ? '—' : $byModel->map(fn ($usd, $m) => sprintf('%s $%.2f', $m ?: '?', $usd))->implode(' · '))
                ->description("{$seconds} second opinions this month"),
            Stat::make('OpenAI editor', EditorSettings::enabled() ? 'Enabled' : 'Disabled')
                ->description((EditorSettings::strategy() === 'cascade' ? EditorSettings::firstModel() . ' → ' : '') . EditorSettings::model() . ($cool ? ' · paused until ' . $cool['until'] : '') . ' · key: ' . EditorSettings::keySource())
                ->color(EditorSettings::enabled() ? 'success' : 'gray'),
            Stat::make('SearXNG', app(WebResearcher::class)->searxngStatus())
                ->description('Research ' . (EditorSettings::researchEnabled() ? 'on' : 'off') . " · {$searches} searches this month"),
            Stat::make('Spent this month', sprintf('$%.2f of $%.2f', EditorBudget::spent(), EditorBudget::limit()))
                ->description(sprintf('$%.2f remaining · month-end estimate $%.2f', EditorBudget::remaining(), EditorPriority::projectedMonthEnd())),
            Stat::make('Average per reviewed article', sprintf('$%.4f', $avg))
                ->description("{$reviewed} articles reviewed · {$researched} needed research"),
            Stat::make('Outcomes', ($by['approved'] ?? 0) . ' approved · ' . ($by['corrected'] ?? 0) . ' corrected')
                ->description(($by['sent_back'] ?? 0) . ' with unresolved concerns · ' . ($by['held'] ?? 0) . ' held · ' . ($by['skipped'] ?? 0) . ' skipped'),
            Stat::make('Tokens this month', number_format($tokensIn) . ' in / ' . number_format($tokensOut) . ' out')
                ->description($published ? round(100 * $publishedReviewed / $published) . "% of {$published} published articles reviewed" : 'no articles published yet this month'),
        ];
    }
}
