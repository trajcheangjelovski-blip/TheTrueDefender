<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;

/**
 * Per-section pace and priority (7 Dec 2026; replaces ranking by daily reserved slots, which let
 * World use its slots in the early morning and then stay silent all day):
 *
 *   section_gap_hours   World 3, Story of Hope 5: the section's rhythm - one post every N hours
 *                       (0 = any time: Politics, US News). Never sooner (viral stories excepted),
 *                       and once N hours have passed the section is DUE: its best story goes
 *                       before every non-viral story of the other sections (7 Dec: the wait
 *                       alone left World and Story of Hope empty, as Politics/US News always
 *                       outranked them).
 *   section_daily_max   World 8, Story of Hope 4: most posts per New York day (0 = no limit).
 *                       Applies to viral stories too.
 *   section_rank_bonus  Politics 6, US News 4, World 2, Story of Hope 0: points added to a
 *                       story's score when ranking; also the section order among viral stories.
 *   urgent_score        90: a story scored this or more is VIRAL. It goes before every
 *                       non-viral story and skips its section's waiting time.
 *
 * SectionTurn::key() orders stories with these; blocked() says whether a section must wait.
 */
class SectionPace
{
    public const DEFAULT_GAPS = ['politics' => 0, 'us-news' => 0, 'world' => 3, 'story-of-hope' => 5];

    public const DEFAULT_MAX = ['politics' => 0, 'us-news' => 0, 'world' => 8, 'story-of-hope' => 4];

    public const DEFAULT_BONUS = ['politics' => 6, 'us-news' => 4, 'world' => 2, 'story-of-hope' => 0];

    public static function viralScore(): int
    {
        return (int) Setting::get('urgent_score', 90);
    }

    public static function isViral(int $score): bool
    {
        return $score >= self::viralScore();
    }

    /**
     * The least score a story needs to take its section's DUE turn (setting section_due_min_score, default 50).
     * Below it, the story only competes on score: a due section must not push a weak item (7 Dec: a holiday
     * shopping list scored 20 in the Story of Hope feed) ahead of real news.
     */
    public static function dueMinScore(): int
    {
        return (int) Setting::get('section_due_min_score', 50);
    }

    public static function gapHours(?string $slug): float
    {
        return max(0.0, (float) (self::map('section_gap_hours', self::DEFAULT_GAPS)[(string) $slug] ?? 0));
    }

    public static function dailyMax(?string $slug): int
    {
        return max(0, (int) (self::map('section_daily_max', self::DEFAULT_MAX)[(string) $slug] ?? 0));
    }

    public static function bonus(?string $slug): int
    {
        return (int) (self::map('section_rank_bonus', self::DEFAULT_BONUS)[(string) $slug] ?? 0);
    }

    /** Posts of this section published today (New York day), breaking news included. */
    public static function publishedToday(string $slug): int
    {
        $catId = Category::where('slug', $slug)->value('id');

        return $catId ? Post::where('category_id', $catId)->where('status', 'published')
            ->whereBetween('published_at', DailyCap::todayRange())->count() : 0;
    }

    /**
     * When the section last published, or (with $countWriting) last started a story that is
     * still being written or is ready to publish. Picking a new story counts those, so two
     * World stories are not written back to back; writing and publishing count only
     * published posts, so two waiting drafts of one section never block each other.
     */
    public static function lastAt(string $slug, bool $countWriting = false, float $withinHours = 24): ?\Illuminate\Support\Carbon
    {
        $catId = Category::where('slug', $slug)->value('id');
        if (! $catId) {
            return null;
        }
        $times = [Post::where('category_id', $catId)->where('status', 'published')->where('published_at', '<=', now())->max('published_at')];
        if ($countWriting) {
            $times[] = Post::where('category_id', $catId)->where('status', 'draft')
                ->whereNotNull('queued_at')->whereNotNull('source_url')
                ->where('queued_at', '>=', now()->subMinutes((int) ceil($withinHours * 60)))
                ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('web_researched_at')->whereNull('review_status'))
                    ->orWhere('review_status', 'ready'))
                ->max('queued_at');
        }
        $times = array_filter($times);

        return $times ? \Illuminate\Support\Carbon::parse(max(array_map(fn ($t) => \Illuminate\Support\Carbon::parse($t)->getTimestamp(), $times))) : null;
    }

    /**
     * Why a story of this section and score must wait now, or null when it may go. The daily
     * maximum applies to every story; the waiting time only to stories below the viral score.
     */
    public static function blocked(?string $slug, int $score, bool $countWriting = false): ?string
    {
        if ($slug === null || $slug === '') {
            return null;
        }
        $max = self::dailyMax($slug);
        if ($max > 0 && self::publishedToday($slug) >= $max) {
            return "{$slug} already has its {$max} posts today";
        }
        $gap = self::gapHours($slug);
        if ($gap <= 0 || self::isViral($score)) {
            return null;
        }
        $last = self::lastAt($slug, $countWriting, $gap);
        $next = $last?->copy()->addMinutes((int) round($gap * 60));
        if ($next && $next->greaterThan(now())) {
            return sprintf('%s waits %sh between posts (next after %s ET, or sooner for a %d+ story)',
                $slug, rtrim(rtrim(number_format($gap, 1), '0'), '.'),
                $next->copy()->setTimezone(config('app.display_timezone', 'America/New_York'))->format('g:i A'), self::viralScore());
        }

        return null;
    }

    /**
     * Is it this section's turn? A section with a rhythm (gap hours > 0) is due once its gap has passed
     * since its last post (with $countWriting, also since it last started a story still being written or
     * waiting to publish) and it is under its daily maximum. Politics and US News (gap 0) are never "due":
     * they post any time on score.
     */
    public static function due(?string $slug, bool $countWriting = false): bool
    {
        return $slug !== null && $slug !== '' && self::gapHours($slug) > 0 && self::blocked($slug, 0, $countWriting) === null;
    }

    /** @return array<string,mixed> saved per-section values over the defaults */
    private static function map(string $key, array $defaults): array
    {
        $raw = Setting::get($key);
        $map = is_array($raw) ? $raw : (is_string($raw) ? json_decode($raw, true) : null);

        return (is_array($map) ? $map : []) + $defaults;
    }
}
