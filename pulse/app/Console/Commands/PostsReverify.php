<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Support\SourcePolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Free re-checks of held stories (7 Dec 2026). A story held for want of another source gets a
 * few checks (setting reverify_minutes, default 10, 30 and 60 minutes after the last attempt):
 * ONE live web search on its headline — no AI, no page downloads. Only when a new independent
 * outlet covers it does the story go back to the AI (StorySynthesizer::retryDue). When every
 * check is used and there is still no new source, a held story is skipped (rejected); a story
 * waiting for manual review stays for the editor, who decides in the admin.
 */
class PostsReverify extends Command
{
    protected $signature = 'posts:reverify {--dry : Show what would happen, change nothing}';

    protected $description = 'Free web-search re-checks of stories held for another source; a new source sends them back to the AI, otherwise they are skipped after the last check.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $delays = SourcePolicy::recheckMinutes();
        $held = Post::where('status', 'draft')
            ->whereNotNull('source_url')
            ->whereIn('review_status', ['needs_research', 'manual_review'])
            ->where('created_at', '>=', now()->subHours(12))
            ->latest('id')->limit(30)->get();

        $checked = $found = $skipped = 0;
        foreach ($held as $post) {
            if (\App\Services\StorySynthesizer::exhaustedFactCheck($post)) {
                // Restore legacy holds erroneously reopened by a source search, without touching a new decision.
                if (! $dry && $post->review_status === 'needs_research') {
                    Post::whereKey($post->id)->where('status', 'draft')->where('review_status', 'needs_research')
                        ->where('updated_at', $post->updated_at)->update(['review_status' => 'manual_review']);
                }
                continue;
            }
            if (\App\Services\OpenAiEditor::isFinal($post) || SourcePolicy::newSourceFound($post)) {
                continue;   // waiting for its AI retry
            }
            if ($post->review_status === 'needs_research' && \App\Services\StorySynthesizer::retryDue($post, 30)) {
                continue;   // an AI failure: posts:synthesize retries it as before
            }
            $state = SourcePolicy::recheckState($post);
            $n = (int) ($state['checks'] ?? 0);

            if ($n >= count($delays)) {
                if ($post->review_status === 'needs_research' && filled($post->queued_at)) {
                    $why = "Skipped: still no second source after {$n} free check(s).";
                    $this->line("  skip #{$post->id} — {$why}  " . Str::limit($post->title, 50));
                    if (! $dry) {
                        $package = (array) $post->research_package;
                        $package['hold_reason'] = $why;
                        $package['verification'] = ['decision' => 'skipped', 'label' => SourcePolicy::LABELS['skipped'], 'reason' => $why,
                            'tier' => SourcePolicy::tier($post->source_url), 'independent' => 1, 'at' => now()->toIso8601String()];
                        $post->forceFill(['review_status' => 'rejected', 'queued_at' => null, 'research_package' => $package])->saveQuietly();
                    }
                    $skipped++;
                }

                continue;
            }
            if (SourcePolicy::nextCheckAt($post)?->greaterThan(now())) {
                continue;
            }

            $checked++;
            $new = SourcePolicy::newCoverage($post);
            $state = ['checks' => $n + 1, 'last_at' => now()->toIso8601String()] + $state;
            if ($new) {
                $found++;
                $state['found_at'] = now()->toIso8601String();
                $state['found'] = array_column($new, 'host');
                $this->info("  #{$post->id} new source(s): " . implode(', ', $state['found']) . ' → back to the AI  ' . Str::limit($post->title, 40));
                if (! $dry && $post->review_status === 'manual_review') {
                    $post->forceFill(['review_status' => 'needs_research'])->saveQuietly();   // corroborated: the normal path decides
                }
            } else {
                $this->line("  #{$post->id} check " . ($n + 1) . '/' . count($delays) . ': no new source  ' . Str::limit($post->title, 50));
            }
            if (! $dry) {
                SourcePolicy::saveRecheckState($post, $state);
            }
        }

        $this->info(($dry ? '[DRY] ' : '') . "Re-checked {$checked} held stor" . ($checked === 1 ? 'y' : 'ies') . " (no AI) · new source for {$found} · skipped {$skipped}.");

        return self::SUCCESS;
    }
}
