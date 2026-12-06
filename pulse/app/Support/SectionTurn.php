<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Which section's story goes next (one story at a time), so the site is not all politics:
 *
 *   1. URGENT: a story the AI screen called urgent, or scored at least `urgent_score`
 *      (default 90: viral / very important) goes first, from any section, politics included.
 *   2. RESERVED SLOTS: until `category_reserve_release` (default 20:00 New York), each section
 *      has daily reserved slots (`category_quotas`, e.g. politics 6, us-news 4, world 2,
 *      story-of-hope 1). The section furthest below its reserve (smallest share used) goes
 *      next with its best story; a story needs `reserve_min_score` (default 50) to use one.
 *   3. EVERYTHING ELSE: best score, the priority section (`priority_section`, politics)
 *      with a small bonus (`priority_section_points`, default 10).
 *
 * Before 6 Dec the priority section always went first, so a politics story scored 0 was
 * taken ahead of a 95-point urgent US story, and nearly only politics was published.
 */
class SectionTurn
{
    /** Stories published today per section (regular news), for the reserves. */
    public static function usedToday(): array
    {
        $out = [];
        foreach (array_keys(DailyCap::sectionSlots()) as $slug) {
            $out[$slug] = DailyCap::usedToday($slug);
        }

        return $out;
    }

    public static function urgentScore(): int
    {
        return (int) Setting::get('urgent_score', 90);
    }

    /**
     * Sort key: compare keys with <=> and take the SMALLEST first.
     *
     * @param  array<string,int>  $used  usedToday()
     * @return array<int,int|float>
     */
    public static function key(?string $slug, int $score, bool $urgent, array $used, ?bool $released = null): array
    {
        if ($urgent || $score >= self::urgentScore()) {
            return [0, 0, -$score];
        }

        $released ??= DailyCap::released();
        $quota = (int) (DailyCap::sectionSlots()[(string) $slug] ?? 0);
        $taken = (int) ($used[(string) $slug] ?? 0);
        if (! $released && $quota > 0 && $taken < $quota && $score >= (int) Setting::get('reserve_min_score', 50)) {
            return [1, round($taken / $quota, 3), -$score];
        }

        $bonus = $slug !== null && $slug === SectionPriority::slug() ? (int) Setting::get('priority_section_points', 10) : 0;

        return [2, 0, -($score + $bonus)];
    }
}
