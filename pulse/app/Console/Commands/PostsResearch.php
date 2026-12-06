<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Models\Setting;
use App\Services\SeoOptimizer;
use App\Services\Rewriter;
use App\Services\WebResearcher;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PostsResearch extends Command
{
    protected $signature = 'posts:research
        {--limit=5 : Max posts to research this run}
        {--window-hours=24 : Only research published posts within this window}
        {--dry : Show what would happen, change nothing}';

    protected $description = 'Web research: for recently PUBLISHED posts, search the open web for other outlets\' coverage and fold their new facts in (freshness updates). Queued DRAFTS are written multi-source up front by posts:synthesize instead. No-op unless a web-search key is configured.';

    /** One story at a time: runs only when no other story step is using the AI. */
    public function handle(): int
    {
        $code = self::SUCCESS;
        // Updating already-published posts waits while a new story is queued to be written:
        // it held the AI for minutes and the new story lost its turn.
        if (\App\Support\StoryPipeline::enabled() && ($waiting = \App\Support\StoryPipeline::storyInProgress()) && blank($waiting->review_status)) {
            $this->info("Story #{$waiting->id} is waiting to be written — freshness updates wait.");

            return $code;
        }
        $ran = \App\Support\StoryPipeline::exclusive('posts:research', function () use (&$code) {
            $code = (int) $this->laravel->call([$this, 'runStep']);
        });
        if (! $ran) {
            $this->info('Another story step is running (' . (\App\Support\StoryPipeline::activeStep() ?? 'busy') . ') — one story at a time, trying again next run.');
        }

        return $code;
    }

    public function runStep(WebResearcher $researcher, Rewriter $rewriter, SeoOptimizer $seo): int
    {
        if (! $researcher->enabled()) {
            $this->info('Web research is disabled (no web-search key set). Nothing to do.');
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $windowH = (float) $this->option('window-hours');
        $dry = (bool) $this->option('dry');
        $cap = (int) Setting::get('max_sources_per_post', 4);

        // Freshness updates for recently PUBLISHED posts. (Queued drafts are
        // written multi-source up front by posts:synthesize, not here.)
        $posts = Post::where('status', 'published')
            ->whereNotNull('source_url')
            ->whereNull('web_researched_at')
            ->where('published_at', '>=', now()->subHours($windowH))
            ->latest('published_at')
            ->limit($limit)
            ->get();

        if ($posts->isEmpty()) {
            $this->info('No recent un-researched published posts. Nothing to do.');
            return self::SUCCESS;
        }

        $this->info(($dry ? '[DRY] ' : '') . "Researching {$posts->count()} post(s)…");
        $added = 0;

        foreach ($posts as $post) {
            $sources = is_array($post->sources) ? $post->sources : [];
            $hosts = collect($sources)->map(fn ($s) => Str::lower((string) parse_url($s['url'] ?? '', PHP_URL_HOST)))
                ->map(fn ($h) => Str::startsWith($h, 'www.') ? substr($h, 4) : $h)->filter()->all();
            $room = max(0, $cap - count($sources));

            if ($room <= 0) {
                if (! $dry) {
                    $post->forceFill(['web_researched_at' => now()])->saveQuietly();
                }
                $this->line("  · #{$post->id} already at source cap — marked researched");
                continue;
            }

            $extra = $researcher->research($post->title, $hosts, $room);

            if ($dry) {
                $names = collect($extra)->pluck('name')->implode(', ');
                $this->line("  ~ #{$post->id} " . Str::limit($post->title, 45) . " → found: " . ($names ?: 'none'));
                continue;
            }

            $mergedAny = false;
            $pipeline = app(\App\Services\EditorialPipeline::class);
            foreach ($extra as $src) {
                $merged = $rewriter->mergeSource($post->title, (string) $post->body, $src['text'], $src['name']);
                // Only accept a merge that added content (never shrinks the article)
                // AND passes the independent fact-check + originality rules — a live
                // article is never changed by an unverified edit.
                if ($merged && str_word_count(strip_tags($merged)) >= str_word_count(strip_tags((string) $post->body))
                    && $pipeline->acceptUpdate($post, $merged, $pipeline->recordedEvidence($post, [$src]))) {
                    $post->body = $merged;
                    $sources[] = array_diff_key($src, ['text' => true]);   // publisher, title, dates
                    $mergedAny = true;
                    $added++;
                }
            }

            $post->forceFill(['sources' => $sources, 'web_researched_at' => now()])->saveQuietly();
            if ($mergedAny) {
                try {
                    $seo->optimizePost($post);
                } catch (\Throwable) {
                }
                $this->info("  ✓ #{$post->id} " . Str::limit($post->title, 45) . " — +" . count($extra) . " outlet(s), now " . count($sources) . " sources");
            } else {
                $this->line("  · #{$post->id} " . Str::limit($post->title, 45) . " — no new coverage found");
            }
        }

        $this->newLine();
        $this->info(($dry ? '[DRY] ' : '') . "Done — merged {$added} web source(s) across {$posts->count()} post(s).");

        return self::SUCCESS;
    }
}
