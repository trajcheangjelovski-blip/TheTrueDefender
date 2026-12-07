<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\IngestedItem;
use App\Models\IngestSource;
use App\Models\Post;
use App\Services\ArticleFetcher;
use App\Services\IngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 7 Dec: posts:fix-drafts ran a full AI rewrite, every 5 minutes and up to 4 times, of drafts that ingest or the
 * editorial pipeline had left out on purpose (#86, #90 short sources; #98 needs_rewrite). None could ever pass, and a
 * re-queued #98 went through research again. Now it only re-reads pages that could not be read, with no AI.
 */
class FixDraftsNoAiTest extends TestCase
{
    use RefreshDatabase;

    private IngestSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();   // any AI call would be recorded; none may be made
        $cat = Category::create(['name' => 'US News', 'slug' => 'us-news']);
        $this->source = IngestSource::create(['name' => 'Feed', 'feed_url' => 'https://feed.test/x', 'category_id' => $cat->id,
            'is_active' => true, 'auto_publish' => true, 'fetch_images' => false, 'ai_image' => false, 'max_items' => 5]);
    }

    private function parked(string $seed, string $error, array $attrs = []): Post
    {
        $post = Post::create($attrs + [
            'title' => "Crews finish {$seed} repairs", 'slug' => "{$seed}-" . uniqid(), 'body' => '<p>Short summary.</p>',
            'status' => 'draft', 'queued_at' => null, 'source_url' => "https://example.com/{$seed}", 'created_at' => now()->subMinutes(30),
        ]);
        IngestedItem::create(['ingest_source_id' => $this->source->id, 'guid' => $post->source_url, 'source_url' => $post->source_url,
            'title' => $post->title, 'status' => 'processed', 'post_id' => $post->id, 'error' => $error]);

        return $post;
    }

    private function pageWords(int $words): void
    {
        $fetcher = \Mockery::mock(ArticleFetcher::class);
        $fetcher->shouldReceive('extract')->andReturn(['text' => str_repeat('word ', $words), 'image' => null, 'published_at' => null]);
        $this->app->instance(ArticleFetcher::class, $fetcher);
    }

    public function test_an_unreadable_draft_is_requeued_without_ai_once_its_page_reads(): void
    {
        $post = $this->parked('unreadable', IngestService::UNREADABLE, ['web_researched_at' => null]);
        $this->pageWords(400);

        $this->artisan('posts:fix-drafts', ['--reprocess-hours' => 3])->assertSuccessful();

        $post->refresh();
        $this->assertNotNull($post->queued_at);
        $this->assertNull($post->web_researched_at);
        $this->assertSame('<p>Short summary.</p>', $post->body);   // the editorial pipeline writes it, not this job
        $this->assertSame(1, (int) $post->fix_attempts);
        Http::assertNothingSent();
    }

    public function test_a_page_still_unreadable_only_counts_the_attempt(): void
    {
        $post = $this->parked('still', IngestService::UNREADABLE);
        $this->pageWords(60);

        $this->artisan('posts:fix-drafts', ['--reprocess-hours' => 3])->assertSuccessful();

        $post->refresh();
        $this->assertNull($post->queued_at);
        $this->assertSame(1, (int) $post->fix_attempts);
        Http::assertNothingSent();
    }

    public function test_drafts_left_out_on_purpose_are_not_touched(): void
    {
        $short = $this->parked('short', 'Not queued: first rewrite 219 words and the source has only 177 words (needs 250+ to research).');
        $bar = $this->parked('bar', 'Final score 40 is below the us-news bar (60): Minor.');
        $held = $this->parked('held', IngestService::UNREADABLE, ['review_status' => 'needs_rewrite', 'web_researched_at' => now()]);
        $this->pageWords(800);

        $this->artisan('posts:fix-drafts', ['--reprocess-hours' => 3])->assertSuccessful();

        foreach ([$short, $bar, $held] as $post) {
            $post->refresh();
            $this->assertNull($post->queued_at, "#{$post->slug} was re-queued");
            $this->assertSame(0, (int) $post->fix_attempts, "#{$post->slug} was retried");
        }
        Http::assertNothingSent();
    }
}
