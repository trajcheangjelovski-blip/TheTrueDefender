<?php

namespace App\Support;

/**
 * Which story goes next (one story at a time), the same everywhere: picking a feed story,
 * writing, and publishing.
 *
 *   1. VIRAL: a story scored at least `urgent_score` (default 90) goes first, in section
 *      order Politics → US News → World → Story of Hope (the order of the section bonuses),
 *      then by score. Example: politics 90 and world 90 → politics.
 *   2. A DUE SECTION (SectionPace::due: World 3h, Story of Hope 5h have passed since its last
 *      post): its stories scored at least section_due_min_score (50) go next, World before
 *      Story of Hope, then by score.
 *   3. EVERYTHING ELSE: score (or the publish rank) + the section bonus (SectionPace:
 *      Politics +6, US News +4, World +2, Story of Hope 0). Example: politics 80 and world
 *      90 → world, which is viral; politics 82 and world 85 → 88 vs 87, politics.
 *
 * A section inside its waiting time (SectionPace::blocked: World 3h, Story of Hope 5h)
 * waits; callers filter those out. Until 7 Dec this filled daily reserved slots instead,
 * which let World use its slots early in the day and then post nothing.
 */
class SectionTurn
{
    public static function urgentScore(): int
    {
        return SectionPace::viralScore();
    }

    /**
     * Sort key: compare keys with <=> and take the SMALLEST first.
     *
     * @param  float|null  $rank  the publish rank (StoryRank) to use instead of the bare score
     * @param  bool  $due  the story's section is due (SectionPace::due; callers work it out once per section)
     * @return array<int,int|float>
     */
    public static function key(?string $slug, int $score, ?float $rank = null, bool $due = false): array
    {
        $bonus = SectionPace::bonus($slug);
        $value = $rank ?? $score;

        if (SectionPace::isViral($score)) {
            return [0, -$bonus, -$value];
        }
        if ($due && $score >= SectionPace::dueMinScore()) {
            return [1, -$bonus, -$value];
        }

        return [2, 0, -($value + $bonus)];
    }
}
