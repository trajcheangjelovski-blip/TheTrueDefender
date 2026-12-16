<?php

namespace App\Support;

use App\Models\EditorReview;
use App\Models\Post;

/**
 * Which articles the OpenAI editor reviews when the budget cannot cover them all (OpenAI Editor settings,
 * priority mode). Priority: breaking news, politics and government, courts, elections, money, allegations,
 * conflicting evidence, a shaky local fact-check, and articles dense with dates and figures.
 */
final class EditorPriority
{
    /** Default cost per reviewed article until real reviews exist (gpt-5.4, ~5k tokens in, ~1.2k out). */
    public const DEFAULT_REVIEW_USD = 0.03;

    /** @return array<int,string> why this article is a priority ([] = not a priority) */
    public static function reasons(?Post $post, array $draft, array $fc = []): array
    {
        $text = mb_strtolower(($draft['headline'] ?? '') . ' ' . strip_tags((string) ($draft['body'] ?? '')));
        $reasons = [];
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
        if (! empty($fc['issues']) || ! empty($fc['unverified'])) {
            $reasons[] = 'low local fact-check confidence';
        }
        if (preg_match_all('/\b(19|20)\d\d\b|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.? \d{1,2}\b|\d[\d,.]*%?/', $text) >= 15) {
            $reasons[] = 'many dates and figures';
        }

        return $reasons;
    }

    /**
     * Would reviewing every article run the budget out before the month ends? Projection: this month's spend
     * + (articles still expected this month × the average cost of a review).
     */
    public static function budgetShort(): bool
    {
        return self::projectedMonthEnd(true) > EditorBudget::limit();
    }

    /** Average cost of a review that made at least one call (last 30 days; the default until there are 5). */
    public static function averageReviewUsd(): float
    {
        $rows = EditorReview::query()->where('created_at', '>=', now()->subDays(30))->where('calls', '>', 0);
        $n = (clone $rows)->count();

        return $n >= 5 ? round((float) $rows->avg('usd'), 5) : self::DEFAULT_REVIEW_USD;
    }

    /** Published articles per day (last 14 days). */
    public static function articlesPerDay(): float
    {
        return round(Post::query()->where('status', 'published')->where('published_at', '>=', now()->subDays(14))->count() / 14, 1);
    }

    /**
     * Estimated spend at the end of this month. $allArticles: as if every remaining article were reviewed;
     * otherwise at this month's daily pace so far.
     */
    public static function projectedMonthEnd(bool $allArticles = false): float
    {
        $now = now()->utc();
        $daysLeft = $now->daysInMonth - $now->day + (1 - ($now->hour * 60 + $now->minute) / 1440);
        $spent = EditorBudget::spent();
        if ($allArticles) {
            return round($spent + self::articlesPerDay() * $daysLeft * self::averageReviewUsd(), 2);
        }
        $elapsed = max(0.25, $now->day - 1 + ($now->hour * 60 + $now->minute) / 1440);

        return round($spent + $spent / $elapsed * $daysLeft, 2);
    }
}
