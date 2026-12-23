<?php

namespace App\Console\Commands;

use App\Models\Post;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Fresh start, keeping today. Permanently delete every post whose effective
 * date (published_at, else created_at) is before the cutoff — default the
 * start of today in the app timezone — so only TODAY's content (news AND
 * opinion) survives, and delete ALL reader polls (and their options).
 *
 * A JSON backup of everything removed is written first. Deleting a post
 * cascades at the database level to its comments, social posts and tag links,
 * and nulls the reference from ingested_items. No AI calls.
 *
 * Quizzes are handled separately by `quiz:reset`. This is irreversible once
 * applied — hence the required --apply flag and the confirmation.
 *
 *   php artisan content:fresh-start                                   # dry run: counts only
 *   php artisan content:fresh-start --apply                           # back up, confirm, delete
 *   php artisan content:fresh-start --since="2026-12-23 00:00:00" --apply --force
 */
class ContentFreshStart extends Command
{
    protected $signature = 'content:fresh-start
        {--since= : Keep posts at/after this datetime; default start of today (app tz)}
        {--apply : Actually delete (without this it is a dry run)}
        {--force : Skip the interactive confirmation (for scripted use)}';

    protected $description = "Keep only today's posts; delete all older posts and ALL reader polls (backup written first). Irreversible. Quizzes: use quiz:reset.";

    public function handle(): int
    {
        $since = $this->option('since') ? Carbon::parse($this->option('since')) : Carbon::today();
        $this->info('Cutoff (keep at/after): ' . $since->toIso8601String() . '  [app tz: ' . config('app.timezone') . ']');

        // Posts to delete: effective date (published_at, else created_at) before the cutoff.
        $deleteFilter = fn ($q) => $q->whereRaw('COALESCE(published_at, created_at) < ?', [$since]);

        $totalPosts = Post::query()->count();
        $toDelete = Post::query()->tap($deleteFilter)->count();
        $toKeep = $totalPosts - $toDelete;
        $pollCount = DB::table('polls')->count();
        $optCount = DB::table('poll_options')->count();

        $this->info("Posts: {$totalPosts} total  ->  KEEP {$toKeep} (today)  |  DELETE {$toDelete} (older).");
        $this->info("Reader polls: DELETE {$pollCount} polls, {$optCount} options (all).");

        if ($toDelete === 0 && $pollCount === 0) {
            $this->info('Nothing to delete.');

            return self::SUCCESS;
        }

        // Always write a backup (even on a dry run) so there is a record of what would go.
        $stamp = now()->format('Ymd-His');
        $path = "backups/fresh-start-{$stamp}.json";
        $posts = Post::query()->tap($deleteFilter)->get()->map(fn (Post $p) => $p->only([
            'id', 'title', 'slug', 'excerpt', 'body', 'takeaways', 'faqs',
            'category_id', 'author_id', 'status', 'is_featured',
            'source_name', 'source_url', 'sources', 'published_at', 'created_at',
            'meta_title', 'meta_description', 'focus_keyword', 'views',
        ]))->all();
        $polls = DB::table('polls')->get()->map(fn ($p) => (array) $p)->all();
        $options = DB::table('poll_options')->get()->map(fn ($o) => (array) $o)->all();
        Storage::disk('local')->put($path, json_encode([
            'generated_at' => now()->toIso8601String(),
            'cutoff' => $since->toIso8601String(),
            'posts_deleted_count' => $toDelete,
            'posts_kept_count' => $toKeep,
            'posts_deleted' => $posts,
            'polls' => $polls,
            'poll_options' => $options,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->info("Backup written: storage/app/private/{$path}");

        if (! $this->option('apply')) {
            $this->warn("DRY RUN — nothing deleted. Re-run with --apply to delete {$toDelete} posts and {$pollCount} polls.");

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Permanently delete {$toDelete} older posts and ALL {$pollCount} reader polls? This cannot be undone.", false)) {
            $this->info('Aborted. Nothing deleted.');

            return self::SUCCESS;
        }

        $deletedPosts = 0;
        $deletedPolls = 0;
        $deletedOpts = 0;
        DB::transaction(function () use ($deleteFilter, &$deletedPosts, &$deletedPolls, &$deletedOpts) {
            // Posts: query-builder delete; DB-level ON DELETE CASCADE / SET NULL handle dependents.
            $deletedPosts = Post::query()->tap($deleteFilter)->delete();
            // Reader polls: options first (in case there is no FK cascade), then polls.
            $deletedOpts = DB::table('poll_options')->delete();
            $deletedPolls = DB::table('polls')->delete();
        });

        $this->info("Deleted {$deletedPosts} posts, {$deletedPolls} polls, {$deletedOpts} poll options.");
        $this->line('Next: php artisan quiz:reset  &&  php artisan view:clear  &&  php artisan cache:clear');

        return self::SUCCESS;
    }
}
