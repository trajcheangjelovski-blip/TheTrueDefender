<?php

namespace App\Support;

use App\Models\Post;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * ONE STORY AT A TIME (setting one_story_at_a_time, default on).
 *
 * A local AI server runs one model call at a time, so parallel work only slows
 * every story down. The story steps that call the AI (posts:synthesize,
 * posts:breaking, posts:fix-drafts, posts:research) share one lock, and feed
 * ingestion (which rewrites new stories with the AI) holds off while a story is
 * in progress or a written story is waiting to publish. A story is finished
 * (researched, written, fact-checked, published) before the next one starts.
 */
class StoryPipeline
{
    private const LOCK = 'story-pipeline';

    private const ACTIVE = 'story-pipeline:active';

    /** Max age of a queued story that still holds up ingestion. */
    private const WAITING_HOURS = 3;

    public static function enabled(): bool
    {
        return (bool) (int) Setting::get('one_story_at_a_time', '1');
    }

    /**
     * Run $fn while holding the pipeline lock. Returns false (without running)
     * when another story step holds it.
     */
    public static function exclusive(string $name, callable $fn): bool
    {
        if (! self::enabled()) {
            $fn();

            return true;
        }
        $lock = Cache::lock(self::LOCK, 3600);
        if (! $lock->get()) {
            return false;
        }
        Cache::put(self::ACTIVE, $name, 3600);
        try {
            $fn();
        } finally {
            Cache::forget(self::ACTIVE);
            $lock->release();
        }

        return true;
    }

    public static function activeStep(): ?string
    {
        return Cache::get(self::ACTIVE);
    }

    /** Should feed ingestion wait? (a story step is running, or a story is next in line) */
    public static function holdIngest(): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        if ($step = self::activeStep()) {
            return "{$step} is working on a story";
        }
        $post = self::storyInProgress();

        return $post ? "story #{$post->id} is not finished yet" : null;
    }

    /**
     * A queued story that will be researched/written next, or a ready story
     * waiting to publish, in a section that still has a slot today.
     */
    public static function storyInProgress(): ?Post
    {
        [$start, $end] = DailyCap::window();
        $now = now($start->getTimezone());
        $inWindow = $now->gte($start->copy()->subMinutes(30)) && $now->lte($end);
        $slugs = \App\Models\Category::pluck('slug', 'id');

        $candidates = Post::where('status', 'draft')
            ->whereNotNull('queued_at')
            ->whereNotNull('source_url')
            ->where('queued_at', '>=', now()->subHours(self::WAITING_HOURS))
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('web_researched_at')->whereNull('review_status'))
                ->orWhere('review_status', 'ready'))
            ->orderByDesc('editorial_score')
            ->limit(50)
            ->get();

        foreach ($candidates as $post) {
            if (! $post->is_breaking && ! $inWindow) {
                continue;   // outside the publishing window only breaking news moves
            }
            if (DailyCap::remainingFor($slugs[$post->category_id] ?? null, (bool) $post->is_breaking) > 0) {
                return $post;
            }
        }

        return null;
    }
}
