<?php

namespace App\Console\Commands;

use App\Models\IngestedItem;
use App\Models\Post;
use App\Services\ArticleFetcher;
use App\Services\IngestService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PostsFixDrafts extends Command
{
    protected $signature = 'posts:fix-drafts
        {--reprocess-hours=24 : Retry drafts newer than this many hours}
        {--delete-hours=0 : Delete drafts older than this many hours (0 = never delete)}
        {--max-attempts=4 : Skip drafts already retried this many times}
        {--dry : Show what would happen, change nothing}';

    protected $description = 'Retry ingest drafts whose article page could not be read: re-read the page (no AI) and re-queue the story once it is readable; optionally delete stale drafts. Runs every 5 min.';

    /** One story at a time: runs only when no other story step is using the AI. */
    public function handle(): int
    {
        $code = self::SUCCESS;
        $ran = \App\Support\StoryPipeline::exclusive('posts:fix-drafts', function () use (&$code) {
            $code = (int) $this->laravel->call([$this, 'runStep']);
        });
        if (! $ran) {
            $this->info('Another story step is running (' . (\App\Support\StoryPipeline::activeStep() ?? 'busy') . ') — one story at a time, trying again next run.');
        }

        return $code;
    }

    public function runStep(ArticleFetcher $articles): int
    {
        $reproCutoff = now()->subHours((float) $this->option('reprocess-hours'));
        $deleteHours = (float) $this->option('delete-hours');
        $maxAttempts = (int) $this->option('max-attempts');
        $dry = (bool) $this->option('dry');

        // Only touch AI-ingested drafts (have a source_url) — never hand-written ones,
        // and NEVER the editorial queue (queued_at set): those are good stories held
        // on purpose for paced promotion, owned by posts:promote-queued, not failures.
        $base = fn () => Post::where('status', 'draft')->whereNotNull('source_url')->whereNull('queued_at');

        // ── 1. Delete stale drafts (only when a delete window is set) ──
        $deleted = 0;
        if ($deleteHours > 0) {
            $old = (clone $base())->where('created_at', '<', now()->subHours($deleteHours))->get();
            $deleted = $old->count();
            $this->info(($dry ? '[DRY] ' : '') . "Deleting {$deleted} stale draft(s) older than {$deleteHours}h…");
            if (! $dry) {
                foreach ($old as $p) {
                    $p->delete(); // post_tag pivot cascades
                }
            }
        }

        // ── 2. Retry drafts parked only because their article page could not be read ──
        // Every other parked draft was left out ON PURPOSE (source too short, below its
        // section's score bar, or held/rejected by the editorial pipeline): retrying those
        // cannot change the decision, so they are not touched. No AI is used here: once the
        // page reads, the story is re-queued and the editorial pipeline researches and
        // writes it like every other story.
        $recent = (clone $base())
            ->whereNull('review_status')
            ->whereNull('web_researched_at')
            ->whereIn('id', IngestedItem::select('post_id')->whereNotNull('post_id')->where('error', IngestService::UNREADABLE))
            ->where('created_at', '>=', $reproCutoff)
            ->where('fix_attempts', '<', $maxAttempts)
            ->get();
        $this->info(($dry ? '[DRY] ' : '') . "Retrying {$recent->count()} unreadable draft(s)…");

        $queued = $stillUnreadable = $failed = 0;

        foreach ($recent as $post) {
            if ($dry) {
                $this->line('#' . $post->id . "  (attempt {$post->fix_attempts})  " . Str::limit($post->title, 50));
                continue;
            }

            // Count the attempt up front so an un-fixable draft (e.g. a video page)
            // stops being retried after --max-attempts instead of forever.
            $post->forceFill(['fix_attempts' => $post->fix_attempts + 1])->saveQuietly();

            try {
                $page = $articles->extract($post->source_url);
                $words = str_word_count((string) ($page['text'] ?? ''));
                if ($words < IngestService::MIN_SOURCE_WORDS) {
                    $this->line("#{$post->id}  source still unreadable or too short ({$words}w) — left as draft (attempt {$post->fix_attempts})");
                    $stillUnreadable++;
                    continue;
                }

                $post->forceFill(['queued_at' => now(), 'web_researched_at' => null])->saveQuietly();
                \App\Support\EditorialLog::write("posts:fix-drafts #{$post->id}: article page readable now ({$words} words) — re-queued for research.");
                $this->info("#{$post->id}  readable now ({$words}w) → re-queued  " . Str::limit($post->title, 50));
                $queued++;
            } catch (\Throwable $e) {
                Log::warning("posts:fix-drafts failed #{$post->id}: " . $e->getMessage());
                $this->warn("#{$post->id}  failed: " . $e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->info(($dry ? '[DRY] ' : '') . "Deleted {$deleted} old · re-queued {$queued} · still unreadable {$stillUnreadable} · failed {$failed}.");

        return self::SUCCESS;
    }
}
