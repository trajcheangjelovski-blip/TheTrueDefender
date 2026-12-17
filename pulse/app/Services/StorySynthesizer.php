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
    /** Two retries: three AI runs per story at most (8 Dec 2026: no story ever passed on a 4th run; ~16 calls each). */
    public const MAX_RETRIES = 2;

    public function enabled(): bool
    {
        return $this->researcher->enabled();
    }

    /**
     * A draft held as "needs research" goes back to the AI (research + write + fact-check,
     * minutes of AI time) only when there is a reason to expect a different result, at most
     * MAX_RETRIES times:
     *  - a free re-check (posts:reverify, a web search, no AI) found a new independent source; or
     *  - the hold was an AI failure (a crash or a failed research call), after $afterMinutes; or
     *  - the fact-check held the written article only for FIXABLE mistakes (no critical error without a
     *    fix): ONE fresh rewrite that is given those findings (fixableFactCheck; 7 Dec, #93 was lost so).
     * Before 7 Dec every held story was re-run every 30 minutes even when nothing had changed.
     */
    public static function retryDue(Post $post, int $afterMinutes): bool
    {
        if (self::exhaustedFactCheck($post) || OpenAiEditor::isFinal($post)) {
            return false;
        }
        if (! in_array($post->review_status, ['needs_research', 'needs_rewrite'], true) || ! $post->web_researched_at
            || (int) Cache::get("re-research:{$post->id}", 0) >= self::MAX_RETRIES) {
            return false;
        }
        if (\App\Support\SourcePolicy::newSourceFound($post)) {
            return true;
        }
        if (self::fixableFactCheck($post) && ! Cache::has("fc-retry:{$post->id}")) {
            return true;
        }
        $aiFailed = (int) Cache::get("story-crash:{$post->id}", 0) >= 2
            || str_starts_with((string) ($post->research_package['hold_reason'] ?? ''), 'research stage failed');

        return $aiFailed && $post->web_researched_at->lte(now()->subMinutes($afterMinutes));
    }

    /**
     * Did the fact-check (not the research or the source rules) hold this written draft, and only for
     * mistakes a rewrite can fix: claims checked, no critical error without a fix?
     */
    public static function fixableFactCheck(Post $post): bool
    {
        $fc = (array) $post->fact_check;
        if (! in_array($post->review_status, ['needs_research', 'needs_rewrite'], true) || ! in_array($fc['verdict'] ?? null, ['needs_research', 'needs_rewrite'], true)
            || filled($post->research_package['hold_reason'] ?? null) || (int) ($fc['claims_checked'] ?? 0) === 0) {
            return false;
        }
        $unfixable = array_filter((array) ($fc['issues'] ?? []),
            fn ($i) => ($i['severity'] ?? '') === 'critical' && blank(trim((string) ($i['fix'] ?? ''))));

        return $unfixable === [];
    }

    /** The findings of the fact-check that held this draft, for the rewrite ('' when there are none). */
    public static function previousFindings(Post $post): string
    {
        if (! self::fixableFactCheck($post)) {
            return '';
        }
        $fc = (array) $post->fact_check;

        return \Illuminate\Support\Str::limit(trim(FactChecker::feedback($fc) . "\n" . FactChecker::unverifiedFeedback($fc)), 3000);
    }

    /** A failed factual rewrite is a human decision, even when another outlet is later found. */
    public static function exhaustedFactCheck(Post $post): bool
    {
        return ! empty($post->research_package['fact_check_exhausted'])
            || str_starts_with((string) ($post->research_package['hold_reason'] ?? ''), 'Fact-check still failed after one automatic rewrite:');
    }

    public static function noteRetry(Post $post): void
    {
        if (self::fixableFactCheck($post)) {
            Cache::put("fc-retry:{$post->id}", 1, now()->addDays(2));   // one fact-check rewrite per story
        }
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
