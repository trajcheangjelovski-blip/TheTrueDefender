<?php

namespace App\Services;

use App\Models\Post;
use Illuminate\Support\Facades\Cache;

/**
 * Writes ONE queued draft through the newsroom pipeline (research → write →
 * independent fact-check → one fix pass → records). Shared by posts:synthesize
 * (regular queue) and BreakingPublisher (fast lane), so both follow the same
 * editorial policy. The draft's review_status records the fact-check verdict;
 * PublishGate only lets "ready" drafts go live.
 */
class StorySynthesizer
{
    public function __construct(
        private WebResearcher $researcher,
        private EditorialPipeline $pipeline,
    ) {}

    /** How many times a "needs research" draft may be researched and rewritten again. */
    public const MAX_RETRIES = 3;

    public function enabled(): bool
    {
        return $this->researcher->enabled();
    }

    /**
     * A draft held as "needs research" goes back to the AI (research + write + fact-check,
     * minutes of AI time) only when there is a reason to expect a different result, at most
     * MAX_RETRIES times:
     *  - a free re-check (posts:reverify, a web search, no AI) found a new independent source; or
     *  - the hold was an AI failure (a crash or a failed research call), after $afterMinutes.
     * Before 7 Dec every held story was re-run every 30 minutes even when nothing had changed.
     */
    public static function retryDue(Post $post, int $afterMinutes): bool
    {
        if ($post->review_status !== 'needs_research' || ! $post->web_researched_at
            || (int) Cache::get("re-research:{$post->id}", 0) >= self::MAX_RETRIES) {
            return false;
        }
        if (\App\Support\SourcePolicy::newSourceFound($post)) {
            return true;
        }
        $aiFailed = (int) Cache::get("story-crash:{$post->id}", 0) >= 2
            || str_starts_with((string) ($post->research_package['hold_reason'] ?? ''), 'research stage failed');

        return $aiFailed && $post->web_researched_at->lte(now()->subMinutes($afterMinutes));
    }

    public static function noteRetry(Post $post): void
    {
        Cache::put("re-research:{$post->id}", (int) Cache::get("re-research:{$post->id}", 0) + 1, now()->addDay());
    }

    /**
     * Returns null when the draft was written and fact-checked, or a short reason
     * it was left as is (not enough sources yet, busy, writer failed, …).
     *
     * @param  array<int,array>|null  $foundOut  sources found (for --dry)
     */
    public function synthesize(Post $post, int $minSources, bool $dry = false, ?array &$foundOut = null): ?string
    {
        if (! $this->enabled()) {
            return 'web research disabled (no web-search key)';
        }
        if ($dry) {
            $foundOut = $this->pipeline->gatherSources($post, 5);

            return count($foundOut) >= $minSources ? null : 'only ' . count($foundOut) . " usable source(s) (need {$minSources})";
        }

        // A story that would pass the age limit before it is written leaves the queue unwritten.
        if ($old = \App\Support\PublishGate::tooOldToStart($post->source_published_at, $post->category?->slug)) {
            $post->forceFill(['review_status' => 'rejected', 'queued_at' => null, 'web_researched_at' => now()])->saveQuietly();
            \Illuminate\Support\Facades\Log::info("Story #{$post->id} skipped before research: {$old}");

            return "skipped: {$old}";
        }

        // posts:synthesize and the breaking fast lane can reach the same draft at once.
        $lock = Cache::lock("synthesize-post:{$post->id}", 600);
        if (! $lock->get()) {
            return 'already being synthesized';
        }

        try {
            $why = $this->pipeline->processDraft($post, $minSources);
            \App\Support\StoryPipeline::noteSuccess();

            return $why;
        } catch (\Throwable $e) {
            \App\Support\StoryPipeline::noteCrash($post, $e);

            return 'failed: ' . mb_substr($e->getMessage(), 0, 200);
        } finally {
            $lock->release();
        }
    }
}
