<?php

namespace App\Jobs;

use App\Models\IngestSource;
use App\Services\IngestService;
use App\Support\StoryPipeline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * One cycle of the RANKED QUEUE (one story at a time):
 *  1. a live post missing its image or SEO 80+ is finished first;
 *  2. while a story is in progress nothing else happens;
 *  3. otherwise every active feed is scanned and each new story scored (kept, never skipped);
 *  4. the best waiting story (politics first, then score) is rewritten into a draft,
 *     which posts:synthesize researches, writes, fact-checks and publishes.
 */
class IngestCycleJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onConnection('redis-ingest')->onQueue('ingest');
    }

    public function uniqueId(): string
    {
        return 'ingest-cycle';
    }

    public function handle(IngestService $ingest): void
    {
        if (StoryPipeline::postNeedingFinish()) {
            StoryPipeline::exclusive('finishing a live post (image + SEO)', fn () => StoryPipeline::finishPublished());

            return;
        }
        if (StoryPipeline::holdIngest()) {
            return;
        }

        $prio = \App\Support\SectionPriority::categoryId();
        $sources = IngestSource::where('is_active', true)
            ->orderByRaw('CASE WHEN category_id = ? THEN 0 ELSE 1 END', [$prio ?? 0])->orderBy('id')->get();
        foreach ($sources as $source) {
            try {
                $ingest->runSource($source);
            } catch (\Throwable $e) {
                Log::warning("Ranked queue scan failed for {$source->name}: " . $e->getMessage());
            }
        }

        if (! StoryPipeline::holdIngest() && ($item = $ingest->processBest())) {
            Log::info("Ranked queue: item #{$item->id} → {$item->status}" . ($item->post_id ? " (post #{$item->post_id})" : '') . ($item->error ? " — {$item->error}" : ''));
        }
    }
}
