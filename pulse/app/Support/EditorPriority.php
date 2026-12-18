<?php

namespace App\Support;

use App\Models\EditorLedgerEntry;
use App\Models\EditorReview;
use App\Models\Post;

/**
 * Budget pacing for the OpenAI editor.
 *  - Which articles are a priority when the budget cannot cover them all (priority mode).
 *  - Cascade: how much must stay reserved so the cheap first review covers every article until month end;
 *    a gpt-5.4 second opinion may only spend what is above that reserve.
 */
final class EditorPriority
{
    /** Defaults until real costs exist (≈6.5k tokens in, ≈1.2k out). */
    public const DEFAULT_FIRST_REVIEW_USD = 0.012;   // gpt-5.4-mini

    public const DEFAULT_REVIEW_USD = 0.035;         // gpt-5.4 alone

    /** Safety margin on the first-review reserve (volume and length vary). */
    public const RESERVE_MARGIN = 1.25;

    /** Reasons that alone make an article a priority; the others count only when three or more apply. */
    public const STRONG = ['breaking news', 'courts and legal', 'elections', 'sensitive allegations', 'conflicting evidence', 'regulatory status'];

    /** @return array<int,string> why this article is sensitive (shown in the monitor) */
    public static function reasons(?Post $post, array $draft, array $fc = []): array
    {
        $text = mb_strtolower(($draft['headline'] ?? '') . ' ' . strip_tags((string) ($draft['body'] ?? '')));
        $reasons = [];
        if (VerificationProfile::mandatory($draft)) {
            $reasons[] = 'regulatory status';
        }
        if ($post?->is_breaking) {
            $reasons[] = 'breaking news';
        }
        $section = (string) $post?->category?->slug;
        if ($section === 'politics' || preg_match('/\b(congress|senate|white house|governor|administration|lawmakers?|legislat\w+|secretary|cabinet|federal agency)\b/', $text)) {
            $reasons[] = 'politics and government';
        }
        if (preg_match('/\b(court|judge|justices?|ruling|ruled|lawsuit|indict\w*|verdict|sentenc\w+|injunction|appeal)\b/', $text)) {
            $reasons[] = 'courts and legal';
        }
        if (preg_match('/\b(election|ballots?|primary|runoff|vote count|polls? (show|close)|candidate)\b/', $text)) {
            $reasons[] = 'elections';
        }
        if (preg_match('/\$\s?\d|\b\d[\d,.]*\s?(%|percent|billion|million)\b|\b(stocks?|inflation|tariffs?|interest rates?|economy|budget deficit)\b/', $text)) {
            $reasons[] = 'financial or economic';
        }
        if (preg_match('/\b(alleg\w+|accused|charged|arrested|suspect|misconduct|abuse|fraud)\b/', $text)) {
            $reasons[] = 'sensitive allegations';
        }
        if (! empty($fc['source_conflicts'])) {
            $reasons[] = 'conflicting evidence';
        }
        // Only real doubt counts: a serious issue, or several claims the local check could not confirm.
        $serious = collect((array) ($fc['issues'] ?? []))->whereIn('severity', ['critical', 'major'])->count();
        if ($serious > 0 || count((array) ($fc['unverified'] ?? [])) >= 2) {
            $reasons[] = 'low local fact-check confidence';
        }
        if (preg_match_all('/\b(19|20)\d\d\b|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.? \d{1,2}\b|\d[\d,.]*%?/', $text) >= 15) {
            $reasons[] = 'many dates and figures';
        }

        return $reasons;
    }

    public static function isPriority(array $reasons): bool
    {
        return array_intersect($reasons, self::STRONG) !== [] || count($reasons) >= 3;
    }

    /** Would reviewing every remaining article this month run past the limit? */
    public static function budgetShort(): bool
    {
        return self::projectedMonthEnd(true) > EditorBudget::limit();
    }

    /** Average cost of one article's whole review (last 30 days; the strategy's default until there are 5). */
    public static function averageReviewUsd(): float
    {
        $rows = EditorReview::query()->where('created_at', '>=', now()->subDays(30))->where('calls', '>', 0);
        $n = (clone $rows)->count();
        if ($n >= 5) {
            return round((float) $rows->avg('usd'), 5);
        }

        return EditorSettings::strategy() === 'cascade' ? self::DEFAULT_FIRST_REVIEW_USD * 1.8 : self::DEFAULT_REVIEW_USD;
    }

    /** Average billed cost of one first review (cascade), from the ledger; the default until there are 10. */
    public static function firstReviewUsd(): float
    {
        $rows = EditorLedgerEntry::query()->where('stage', 'first_review')->where('status', 'charged')->where('created_at', '>=', now()->subDays(30));

        return (clone $rows)->count() >= 10 ? round((float) $rows->avg('charged_usd'), 5) : self::DEFAULT_FIRST_REVIEW_USD;
    }

    /**
     * Articles per day for budget pacing: the admin setting if given, otherwise the median of the last 14
     * complete days (New York time) on which the site was publishing (5+ articles). The median ignores a day the
     * local AI was off as well as the odd busy day. 40 until there is history.
     */
    public static function articlesPerDay(): float
    {
        if (($set = EditorSettings::expectedArticlesPerDay()) !== null) {
            return $set;
        }
        $today = now()->setTimezone('America/New_York')->startOfDay();
        $days = Post::query()->where('status', 'published')
            ->where('published_at', '>=', $today->copy()->subDays(14)->utc())->where('published_at', '<', $today->copy()->utc())
            ->pluck('published_at')
            ->countBy(fn ($at) => $at->copy()->setTimezone('America/New_York')->toDateString())
            ->filter(fn ($n) => $n >= 5)->sort()->values();
        if ($days->count() < 3) {
            return 40.0;
        }
        $mid = intdiv($days->count(), 2);

        return round($days->count() % 2 ? $days[$mid] : ($days[$mid - 1] + $days[$mid]) / 2, 1);
    }

    /** Days left in this month, counting the rest of today. */
    public static function daysLeft(): float
    {
        $now = now()->utc();

        return $now->daysInMonth - $now->day + (1 - ($now->hour * 60 + $now->minute) / 1440);
    }

    /** What must stay unspent so the first review covers every article until month end. */
    public static function monthReserve(): float
    {
        return round(self::articlesPerDay() * self::daysLeft() * self::firstReviewUsd() * self::RESERVE_MARGIN, 4);
    }

    /** May a second opinion costing at most $worst run without eating into the first reviews' reserve? */
    public static function secondOpinionFits(float $worst): bool
    {
        return EditorBudget::spent() + $worst + self::monthReserve() <= EditorBudget::limit();
    }

    /**
     * Estimated spend at the end of this month. $allArticles: as if every remaining article were reviewed;
     * otherwise at this month's daily pace so far.
     */
    public static function projectedMonthEnd(bool $allArticles = false): float
    {
        $now = now()->utc();
        $spent = EditorBudget::spent();
        if ($allArticles) {
            $perArticle = EditorSettings::strategy() === 'cascade' ? self::firstReviewUsd() : self::averageReviewUsd();

            return round($spent + self::articlesPerDay() * self::daysLeft() * $perArticle, 2);
        }
        $elapsed = max(0.25, $now->day - 1 + ($now->hour * 60 + $now->minute) / 1440);

        return round($spent + $spent / $elapsed * self::daysLeft(), 2);
    }
}
