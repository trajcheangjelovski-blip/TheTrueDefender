<?php

namespace App\Console\Commands;

use App\Jobs\IngestSourceJob;
use App\Models\IngestSource;
use App\Services\IngestService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ingest:run {--sync : Ingest every feed in this process, one after another (old behaviour)}')]
#[Description('Fetch active news feeds, AI-rewrite new items, and create posts (queues one parallel job per feed)')]
class IngestRun extends Command
{
    public function handle(IngestService $ingest): int
    {
        if ($this->option('sync')) {
            $this->info('Running news ingest…');
            $count = $ingest->runAll();
            $this->info("Ingest complete — {$count} new post(s) created.");

            return self::SUCCESS;
        }

        if (! \App\Support\StoryPipeline::postNeedingFinish() && ($why = \App\Support\StoryPipeline::holdIngest())) {
            $this->info("Ingest waiting: {$why} (one story at a time).");

            return self::SUCCESS;
        }

        // Ranked queue (one story at a time): one cycle job scans, scores and takes the best story.
        if (\App\Support\StoryPipeline::enabled()) {
            \App\Jobs\IngestCycleJob::dispatch();
            $this->info('Queued a ranked-queue cycle.');

            return self::SUCCESS;
        }

        // One job per feed on the `ingest` queue; feeds still being processed are
        // skipped by the job's uniqueness lock, so dispatching every minute is safe.
        // Priority section (setting priority_section, default politics) is queued first.
        $prio = \App\Support\SectionPriority::categoryId();
        $ids = IngestSource::where('is_active', true)
            ->orderByRaw('CASE WHEN category_id = ? THEN 0 ELSE 1 END', [$prio ?? 0])
            ->orderBy('id')
            ->pluck('id');
        foreach ($ids as $id) {
            IngestSourceJob::dispatch($id);
        }
        $this->info("Queued ingest for {$ids->count()} feed(s).");

        return self::SUCCESS;
    }
}
