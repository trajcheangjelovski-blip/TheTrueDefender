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

    private const FAIL_STREAK = 'story-pipeline:fail-streak';

    private const PAUSED_UNTIL = 'story-pipeline:paused-until';

    /**
     * One failed story never stops the others: a story whose processing crashes (AI timeout,
     * home PC offline) twice is set aside (needs_research, retried later like any held story)
     * and the next story goes ahead. Only when stories fail several times IN A ROW
     * (setting pipeline_pause_after_failures, default 5) does the pipeline pause, for
     * pipeline_pause_minutes (default 30). One success resets the count.
     */
    public static function noteCrash(Post $post, \Throwable $e): void
    {
        $key = "story-crash:{$post->id}";
        $crashes = (int) Cache::get($key, 0) + 1;
        Cache::put($key, $crashes, now()->addDay());
        if ($crashes >= 2 && $post->status === 'draft') {
            $post->forceFill(['review_status' => 'needs_research', 'web_researched_at' => now()])->saveQuietly();
            \App\Services\StorySynthesizer::noteRetry($post);
        }

        $streak = (int) Cache::get(self::FAIL_STREAK, 0) + 1;
        Cache::put(self::FAIL_STREAK, $streak, now()->addHours(12));
        $max = max(1, (int) Setting::get('pipeline_pause_after_failures', 5));
        \Illuminate\Support\Facades\Log::warning("Story #{$post->id} failed ({$crashes}x; {$streak} in a row): " . $e->getMessage());
        if ($streak >= $max) {
            $minutes = max(5, (int) Setting::get('pipeline_pause_minutes', 30));
            Cache::put(self::PAUSED_UNTIL, now()->addMinutes($minutes)->toIso8601String(), now()->addMinutes($minutes));
            \Illuminate\Support\Facades\Log::error("Story pipeline paused for {$minutes} min: {$streak} stories failed in a row (last: " . $e->getMessage() . ')');
        }
    }

    public static function noteSuccess(): void
    {
        Cache::forget(self::FAIL_STREAK);
    }

    /** Why the pipeline is paused, or null. */
    public static function paused(): ?string
    {
        $until = Cache::get(self::PAUSED_UNTIL);

        return $until ? 'paused until ' . \Illuminate\Support\Carbon::parse($until)->format('H:i') . ' UTC after ' . (int) Cache::get(self::FAIL_STREAK, 0) . ' failures in a row' : null;
    }

    public static function enabled(): bool
    {
        return (bool) (int) Setting::get('one_story_at_a_time', '1');
    }

    /**
     * Run $fn while holding the pipeline lock. Returns false (without running)
     * when another story step holds it.
     */
    public static function exclusive(string $name, callable $fn, int $waitSeconds = 0): bool
    {
        if (self::paused()) {
            return false;   // many stories failed in a row: wait, then try again
        }
        if (! self::enabled()) {
            $fn();

            return true;
        }
        $lock = Cache::lock(self::LOCK, 14400);
        // $waitSeconds: wait for a short step to finish instead of giving up. The scheduler starts
        // several story steps in the same second; the one that writes new stories kept losing.
        try {
            $got = $waitSeconds > 0 ? $lock->block($waitSeconds) : $lock->get();
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $got = false;
        }
        if (! $got) {
            return false;
        }
        Cache::put(self::ACTIVE, $name, 14400);
        try {
            $fn();
        } finally {
            Cache::forget(self::ACTIVE);
            $lock->release();
        }

        return true;
    }

    /** A post published in the last 12h still missing its image or SEO 80+ (max 3 attempts each). */
    public static function postNeedingFinish(): ?Post
    {
        return Post::where('status', 'published')
            ->where('published_at', '>=', now()->subHours(12))
            ->where(fn ($q) => $q->whereNull('featured_image')->orWhere('featured_image', '')
                ->orWhereNull('seo_score')->orWhere('seo_score', '<', 80))
            ->orderByDesc('published_at')
            ->get()
            ->first(fn ($p) => (blank($p->featured_image) || ! \App\Services\OpenAiEditor::isFinal($p))
                && (int) Cache::get("finish-attempts:{$p->id}", 0) < 3);
    }

    /** Give live posts their featured image and raise SEO to 80+ (call while holding the lock). */
    public static function finishPublished(): int
    {
        $done = 0;
        while ($post = self::postNeedingFinish()) {
            Cache::put("finish-attempts:{$post->id}", (int) Cache::get("finish-attempts:{$post->id}", 0) + 1, now()->addDay());
            if (blank($post->featured_image)) {
                try {
                    if ($id = app(\App\Services\ImageService::class)->forPost($post)) {
                        $post->forceFill(['featured_image' => $id])->saveQuietly();
                    }
                } catch (\Throwable) {
                }
            }
            if (! \App\Services\OpenAiEditor::isFinal($post) && (int) ($post->seo_score ?? 0) < 80) {
                try {
                    app(\App\Services\SeoBooster::class)->boost($post->fresh());
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Finish post #{$post->id}: SEO boost failed: " . $e->getMessage());
                }
            }
            $post->refresh();
            \Illuminate\Support\Facades\Log::info("Finish post #{$post->id}: image=" . ($post->featured_image ? 'yes' : 'no') . " seo={$post->seo_score}");
            $done++;
        }

        return $done;
    }

    public static function activeStep(): ?string
    {
        return Cache::get(self::ACTIVE);
    }

    /** Should feed ingestion wait? (a story step is running, or a story is next in line) */
    public static function holdIngest(): ?string
    {
        if ($paused = self::paused()) {
            return $paused;
        }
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
    /** Cache key marking a ready story the final check held (set by posts:promote-queued). */
    public static function finalHoldKey(int $postId): string
    {
        return "final-check-held:{$postId}";
    }

    /**
     * A low-value story (editorial score under min_write_score, default 55; 8 Dec 2026: a pizza price, winter tips for
     * dogs, HOA fees - about 5 AI calls each) is not written while a better story is queued for writing. It is written
     * anyway once the site has had no new post for quiet_minutes (default 90). Breaking news and a story of a section
     * that is due (World 3h, Story of Hope 5h) are exempt.
     */
    public static function lowValueWaits(Post $post, ?string $slug = null): bool
    {
        $min = (int) Setting::get('min_write_score', 55);
        if ($min <= 0 || $post->is_breaking || (int) $post->editorial_score >= $min) {
            return false;
        }
        $slug ??= \App\Models\Category::whereKey($post->category_id)->value('slug');
        if (SectionPace::due($slug)) {
            return false;
        }
        $quiet = max(0, (int) Setting::get('quiet_minutes', 90));
        if ($quiet > 0 && ! Post::where('status', 'published')->where('published_at', '>=', now()->subMinutes($quiet))->exists()) {
            return false;
        }

        return Post::where('status', 'draft')->whereNotNull('queued_at')->whereNotNull('source_url')
            ->whereNull('web_researched_at')->where('queued_at', '>=', now()->subHours(self::WAITING_HOURS))
            ->where('editorial_score', '>=', $min)->whereKeyNot($post->id)->exists();
    }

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
            // A "ready" story the publish gate rejects (stale, too short, a wording rule) cannot be
            // published by waiting, so it must not hold up the next story (one did for 3 hours on 6 Dec).
            if ($post->review_status === 'ready'
                && PublishGate::failures($post, $post->is_breaking ? \App\Services\BreakingPublisher::minSources() : null) !== []) {
                continue;
            }
            // Same for one the final check held at its last promotion attempt (7 Dec: #99, "research could not
            // establish the event", held every new story for 3 hours). posts:promote-queued sets the mark and
            // keeps re-checking it; a story that later passes is published as usual.
            if ($post->review_status === 'ready' && ! PublicationSeo::passes($post->seo_score)) {
                continue;
            }
            if ($post->review_status === 'ready' && Cache::has(self::finalHoldKey($post->id))) {
                continue;
            }
            // A low-value story that waits for better ones is not written yet, so it must not hold up ingestion.
            if (blank($post->review_status) && self::lowValueWaits($post, $slugs[$post->category_id] ?? null)) {
                continue;
            }
            // Its section is inside its waiting time (World 3h, Story of Hope 6h): it can't publish
            // yet, so it must not hold up the next story either.
            if (! $post->is_breaking && SectionPace::blocked($slugs[$post->category_id] ?? null, (int) $post->editorial_score) !== null) {
                continue;
            }
            if (DailyCap::remainingFor($slugs[$post->category_id] ?? null, (bool) $post->is_breaking) > 0) {
                return $post;
            }
        }

        return null;
    }
}
