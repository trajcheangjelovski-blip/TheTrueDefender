<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Models\Setting;
use App\Services\StorySynthesizer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * RESEARCH-FIRST SYNTHESIS for queued drafts — the new content model's writer.
 *
 * For each queued draft: search the open web (Brave) for OTHER outlets covering
 * the same story, then write the whole article ONCE under the editorial policy and
 * run the independent fact-check (EditorialPipeline). Only drafts the fact-check
 * marks "ready" can clear PublishGate and be promoted by posts:promote-queued.
 *
 * Cost-safe: it only spends an AI synthesis call when enough extra sources were
 * actually found to clear the multi-source bar — a story with no other coverage
 * is left in the queue (it will expire) rather than written up single-source.
 *
 * No-op unless a web-search key (Brave) is configured.
 *
 *   php artisan posts:synthesize            # process queued drafts
 *   php artisan posts:synthesize --dry      # show what would happen, change nothing
 */
class PostsSynthesize extends Command
{
    protected $signature = 'posts:synthesize
        {--limit=5 : Max drafts to synthesize this run}
        {--dry : Show what would happen, change nothing}';

    protected $description = 'Newsroom pipeline for queued drafts: research other outlets, write under the editorial policy, independent fact-check (+ fix passes). Only "ready" drafts can be promoted. No-op without a web-search key.';

    /**
     * Cost control: GPT-5.4 research is spent only on stories that can realistically
     * win a slot. Per section: its open slots today + 1 spare, minus stories already
     * researched and ready there, taken best-ranked first (StoryRank). Breaking news
     * always qualifies. Outside the publishing window (except its last 30 minutes
     * before opening) only breaking news is researched. research_top_candidates_only=0
     * researches every queued story.
     */
    private function slotCandidates(\Illuminate\Support\Collection $posts): \Illuminate\Support\Collection
    {
        // No daily cap (the AI runs on our own PC, research costs nothing): every queued story
        // may be researched; SectionTurn already decides the order. Holding back a story the
        // ranked queue picked left it "in progress" for hours and stopped new stories.
        if (! (bool) (int) Setting::get('research_top_candidates_only', '1') || \App\Support\DailyCap::cap() <= 0) {
            return $posts;
        }
        [$start, $end] = \App\Support\DailyCap::window();
        $now = now($start->getTimezone());
        $inWindow = $now->gte($start->copy()->subMinutes(30)) && $now->lte($end);
        $spare = max(0, (int) Setting::get('research_candidates_spare', 1));
        $slugs = \App\Models\Category::pluck('slug', 'id');
        $open = \App\Support\DailyCap::unfilledSlots();
        $released = \App\Support\DailyCap::released();
        $readyBySection = Post::where('status', 'draft')->whereNotNull('queued_at')->where('review_status', 'ready')
            ->where('seo_score', '>=', \App\Support\PublicationSeo::MINIMUM)
            ->get(['id', 'category_id'])->countBy(fn ($p) => $slugs[$p->category_id] ?? '?');
        $readyTotal = $readyBySection->sum();

        $taken = [];
        $out = collect();
        foreach ($posts as $p) {   // already in SectionTurn order (runStep)
            $slug = $slugs[$p->category_id] ?? '?';
            if ($p->is_breaking) {
                $out->push($p);   // the fast lane always researches breaking news

                continue;
            }
            if (! $inWindow) {
                continue;
            }
            $room = $released
                ? max(0, \App\Support\DailyCap::remaining() + $spare - $readyTotal - array_sum($taken))
                : max(0, ($open[$slug] ?? 0) + (($open[$slug] ?? 0) > 0 ? $spare : 0) - ($readyBySection[$slug] ?? 0) - ($taken[$slug] ?? 0));
            if ($room > 0) {
                $taken[$slug] = ($taken[$slug] ?? 0) + 1;
                $out->push($p);
            } else {
                $this->line("  · #{$p->id} not a slot candidate right now — not researched (saves research cost)  " . Str::limit($p->title, 40));
            }
        }

        return $out;
    }

    /** The best-scored queued "ready" story held only for wording, structure or length, not rescued before. */
    private function rescueCandidate(): ?Post
    {
        return Post::where('status', 'draft')->whereNotNull('queued_at')->where('review_status', 'ready')
            ->orderByDesc('editorial_score')->limit(20)->get()
            ->first(fn ($p) => ! \App\Services\OpenAiEditor::isFinal($p) && empty($p->research_package['rescue'])
                && \App\Services\EditorialPipeline::rescuable(\App\Support\PublishGate::failures($p, $p->is_breaking ? \App\Services\BreakingPublisher::minSources() : null)));
    }

    /** One story at a time: runs only when no other story step is using the AI. */
    public function handle(): int
    {
        $code = self::SUCCESS;
        $ran = \App\Support\StoryPipeline::exclusive('posts:synthesize', function () use (&$code) {
            $code = (int) $this->laravel->call([$this, 'runStep']);
            if (! $this->option('dry')) {
                $this->call('posts:promote-queued', ['--per-run' => 1]);
                \App\Support\StoryPipeline::finishPublished();   // image + SEO 80+ before the next story
            }
        }, $this->option('dry') ? 0 : 240);   // new stories first: wait up to 4 min for a shorter step
        if (! $ran) {
            $this->info('Another story step is running (' . (\App\Support\StoryPipeline::activeStep() ?? 'busy') . ') — one story at a time, trying again next run.');
        }

        return $code;
    }

    public function runStep(StorySynthesizer $synth): int
    {
        if (! $synth->enabled()) {
            $this->info('Web research (Brave) is disabled — no web-search key set. Nothing to do.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $dry = (bool) $this->option('dry');
        $minSources = (int) Setting::get('min_sources_to_publish', 3);

        // A finished, fact-checked story held only for wording or length gets ONE rescue round first: 2 AI calls
        // to publish a story that already cost ~5, before starting a new one (EditorialPipeline::rescue).
        if (! $dry && ($held = $this->rescueCandidate())) {
            $why = app(\App\Services\EditorialPipeline::class)->rescue($held);
            $this->info("  ↺ #{$held->id} rescue round: " . ($why ?? 'now passes the publish gate') . '  — ' . Str::limit($held->title, 40));

            return self::SUCCESS;
        }

        // Not yet researched — or held as "needs research" and due again (StorySynthesizer::retryDue:
        // a free re-check found a new source, or the AI failed last time; max 3 retries).
        $posts = Post::where('status', 'draft')
            ->whereNotNull('queued_at')
            ->whereNotNull('source_url')
            ->where(fn ($q) => $q->whereNull('web_researched_at')->orWhereIn('review_status', ['needs_research', 'needs_rewrite']))
            ->orderByDesc('editorial_score')
            ->orderByDesc('queued_at')
            ->limit(200)
            ->get()
            ->filter(fn ($p) => blank($p->web_researched_at) || \App\Services\StorySynthesizer::retryDue($p, 30));
        // Breaking first, then viral (90+) in section order, then score + section bonus (SectionTurn).
        // A story whose section is inside its waiting time (SectionPace: World 3h, Story of Hope 5h
        // since its last published post) is not written yet; a DUE section's story is written first.
        $slugs = \App\Models\Category::pluck('slug', 'id');
        $due = [];
        $key = function ($p) use ($slugs, &$due) {
            $slug = $slugs[$p->category_id] ?? null;

            return array_merge([$p->is_breaking ? 0 : 1, filled($p->web_researched_at) ? 1 : 0], \App\Support\SectionTurn::key($slug, (int) $p->editorial_score, null,
                $due[(string) $slug] ??= \App\Support\SectionPace::due($slug)));
        };
        $posts = $posts->filter(fn ($p) => $p->is_breaking || \App\Support\SectionPace::blocked($slugs[$p->category_id] ?? null, (int) $p->editorial_score) === null)
            ->sort(fn ($a, $b) => $key($a) <=> $key($b))->values();
        // A low-value story waits while a better one is queued (StoryPipeline::lowValueWaits; min_write_score 55).
        $posts = $posts->reject(fn ($p) => \App\Support\StoryPipeline::lowValueWaits($p, $slugs[$p->category_id] ?? null))->values();
        $posts = $this->slotCandidates($posts)->take($limit)->values();

        if ($posts->isEmpty()) {
            $this->info('No queued drafts awaiting synthesis.');

            return self::SUCCESS;
        }

        $this->info(($dry ? '[DRY] ' : '') . "Synthesizing up to {$posts->count()} draft(s)…");
        $done = 0;

        foreach ($posts as $post) {
            $found = [];
            if (! $dry && filled($post->web_researched_at)) {
                \App\Services\StorySynthesizer::noteRetry($post);
            }
            $why = $synth->synthesize($post, $minSources, $dry, $found);

            if ($why !== null) {
                $this->line("  · #{$post->id} {$why} — left queued  " . Str::limit($post->title, 40));
                continue;
            }
            if ($dry) {
                $this->line("  ~ #{$post->id} would synthesize with: " . collect($found)->pluck('name')->implode(', ') . '  — ' . Str::limit($post->title, 40));
                continue;
            }

            $post->refresh();
            $this->info("  ✓ #{$post->id} written from " . count((array) $post->sources) . " sources · fact-check: {$post->review_status} ("
                . (int) ($post->fact_check['critical'] ?? 0) . ' critical)  — ' . Str::limit($post->title, 40));
            $done++;
        }

        $this->newLine();
        $this->info(($dry ? '[DRY] ' : '') . "Done — synthesized {$done} draft(s). promote-queued publishes only drafts the fact-check marked \"ready\".");

        return self::SUCCESS;
    }
}
