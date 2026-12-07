<?php

namespace App\Console\Commands;

use App\Models\Post;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Why stories were held from publishing, by rule (8 Dec): read from the editorial log's "Held #N from publishing
 * (rules)" lines. Each story counts once per rule; stories not written yet ("not checked") are left out. The rules at the top are what to fix next so stories flow.
 *
 *   php artisan posts:hold-report              # last 24 hours
 *   php artisan posts:hold-report --hours=72
 *   php artisan posts:hold-report --log        # also write the summary to the editorial log (scheduled daily)
 */
class PostsHoldReport extends Command
{
    protected $signature = 'posts:hold-report
        {--hours=24 : Look back this many hours}
        {--log : Also write the summary to the editorial log}';

    protected $description = 'Why stories were held from publishing, by rule, and which finished stories are held now.';

    public function handle(): int
    {
        $since = now()->subHours((float) $this->option('hours'));
        $byRule = [];
        for ($day = $since->copy()->startOfDay(); $day->lte(now()); $day->addDay()) {
            $file = storage_path('logs/editorial-' . $day->format('Y-m-d') . '.log');
            if (! is_file($file)) {
                continue;
            }
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (! preg_match('/^\[([0-9-]+ [0-9:]+)\][^:]*: Held #(\d+) from publishing \(([^)]*)\)/', $line, $m)) {
                    continue;
                }
                if (\Illuminate\Support\Carbon::parse($m[1])->lt($since)) {
                    continue;
                }
                if (str_contains($line, "status: not checked")) {
                    continue;   // a story still waiting to be written, not a problem
                }
                foreach (array_map('trim', explode(',', $m[3])) as $rule) {
                    $rule = preg_replace('/-\d+$/', '', $rule);   // person-intro-1 → person-intro
                    $byRule[$rule][(int) $m[2]] = true;
                }
            }
        }

        $ids = array_unique(array_merge(...array_map('array_keys', array_values($byRule) ?: [[]])));
        $published = $ids ? Post::whereIn('id', $ids)->where('status', 'published')->pluck('id')->flip()->all() : [];
        uasort($byRule, fn ($a, $b) => count($b) <=> count($a));

        $lines = [];
        foreach ($byRule as $rule => $posts) {
            $later = count(array_intersect_key($posts, $published));
            $lines[] = sprintf('%-28s %3d stories (%d published later)', $rule, count($posts), $later);
        }
        $this->info('Held from publishing in the last ' . $this->option('hours') . ' h, by rule (stories counted once per rule):');
        foreach ($lines ?: ['nothing held'] as $l) {
            $this->line('  ' . $l);
        }

        $held = Post::where('status', 'draft')->whereNotNull('queued_at')->where('review_status', 'ready')->get()
            ->map(fn ($p) => [$p, \App\Support\PublishGate::failures($p)])->filter(fn ($x) => $x[1] !== []);
        $this->newLine();
        $this->info('Finished (fact-checked) stories held now: ' . $held->count());
        foreach ($held as [$p, $fails]) {
            $this->line("  #{$p->id} " . implode(', ', array_keys($fails)) . (empty($p->research_package['rescue']) ? '' : ' (rescue round used)')
                . '  — ' . Str::limit($p->title, 50));
        }

        if ($this->option('log')) {
            \App\Support\EditorialLog::write('Hold report (' . $this->option('hours') . ' h): '
                . ($byRule ? implode('; ', array_map(fn ($r, $p) => "{$r} " . count($p), array_keys($byRule), $byRule)) : 'nothing held')
                . " · finished stories held now: {$held->count()}");
        }

        return self::SUCCESS;
    }
}
