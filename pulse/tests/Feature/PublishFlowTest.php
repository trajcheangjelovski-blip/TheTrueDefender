<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Services\ImageService;
use App\Services\SeoBooster;
use App\Services\StorySynthesizer;
use App\Support\Publisher;
use App\Support\PublishGate;
use App\Support\StoryPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec 2026: time lost on stories that never publish. A fact-checked story is not held for wording alone (it is
 * published and flagged for an editor), a checked story with 2+ sources is complete at 500 words, a story gets at
 * most three AI runs, and a low-value story waits while a better one is queued.
 */
class PublishFlowTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '<p>The Army carried out the execution at Fort Leavenworth on Saturday afternoon, sources said.</p>'
        . '<p>Lawyers for the condemned man had asked a lower court in Kansas to halt the execution on Friday night. '
        . 'Courts denied the last-minute requests to stop the execution before it went ahead as scheduled.</p>'
        . '<p>Acting Army Secretary Adam Telle announced the time of death to reporters gathered outside the prison gates.</p>';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Setting::put('min_sources_to_publish', '2');
    }

    private function story(array $attrs = [], string $status = 'ready', string $slug = 'us-news'): Post
    {
        $cat = Category::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        $post = Post::create($attrs + [
            'title' => 'Army carries out first military execution in decades at Fort Leavenworth', 'slug' => 'p-' . uniqid(),
            'excerpt' => 'Acting Army Secretary Adam Telle announced the time of death outside the prison gates.',
            'body' => self::BODY, 'category_id' => $cat->id, 'status' => 'draft', 'queued_at' => now()->subMinutes(20),
            'source_url' => 'https://www.cbsnews.com/a', 'source_published_at' => now()->subMinutes(60),
            'sources' => [['name' => 'CBS News', 'url' => 'https://www.cbsnews.com/a'], ['name' => 'AP', 'url' => 'https://apnews.com/b']],
            'editorial_score' => 80, 'push_notified_at' => now(), 'social_posted_at' => now(),
        ]);
        $post->forceFill(['review_status' => $status, 'fact_check' => ['verdict' => $status, 'unverified' => [], 'issues' => []]])->save();

        return $post;
    }

    public function test_seo_floor_includes_80_and_never_penalizes_a_score_over_90(): void
    {
        foreach ([null, 0, 79, 101] as $score) {
            $this->assertFalse(\App\Support\PublicationSeo::passes($score));
        }
        foreach ([80, 82, 90, 91, 100] as $score) {
            $this->assertTrue(\App\Support\PublicationSeo::passes($score));
        }
    }

    public function test_missing_or_stale_seo_is_recomputed_before_publish_without_network(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $images = \Mockery::mock(ImageService::class);
        $images->shouldNotReceive('forPost');
        $booster = \Mockery::mock(SeoBooster::class);
        $booster->shouldNotReceive('boost');
        foreach ([null, 99] as $score) {
            $post = $this->story(['seo_score' => $score, 'body' => '<p>Short text.</p>']);
            $this->assertFalse(Publisher::publish($post, $images, $booster));
            $this->assertSame('draft', $post->refresh()->status);
            $this->assertNull($post->published_at);
            $this->assertNotNull($post->seo_score);
            $this->assertLessThan(80, $post->seo_score);
            $this->assertSame('local', $post->seo_analysis['engine']);
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_a_real_optimized_final_draft_reaches_the_seo_floor_and_publishes(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $text = '<p>The river trail opened in May. The path is free for all to use.</p><h2>Walking from town</h2>';
        $text .= str_repeat('<p>Walk from the park to the lake. Stop to rest on the bench by the big tree.</p>', 20);
        $text .= '<p>The <a href="https://example.org/">river trail</a> ends at the lake.</p>';
        $post = $this->story(['body' => $text, 'title' => 'River trail opens for spring walks in town',
            'focus_keyword' => 'river trail', 'seo_score' => 40, 'featured_image' => 'photo.jpg',
            'meta_description' => 'The new river trail links the town park to the lake and gives walkers a free route through the woods, with benches along the way.',
            'research_package' => ['openai_editor' => ['final_review' => true]]]);
        $this->assertTrue(Publisher::publish($post, \Mockery::mock(ImageService::class), \Mockery::mock(SeoBooster::class)));
        $this->assertSame('published', $post->refresh()->status);
        $this->assertGreaterThanOrEqual(80, $post->seo_score);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_manual_publish_cannot_submit_an_old_high_score(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Support\PublicationSeo::manual(new Post, ['title' => 'Example', 'body' => '<p>Draft.</p>',
            'status' => 'published', 'seo_score' => 100]);
    }

    public function test_866_concurrent_and_stale_publishers_cannot_publish_twice(): void
    {
        // This scenario isolates a non-SEO rule. Supply a passing on-page assessment.
        $this->partialMock(\App\Services\SeoAnalyzer::class)->shouldReceive('reviewedScore')->andReturn(['score' => 91]);
        $post = $this->story(['research_package' => ['openai_editor' => ['final_review' => true]]]);
        $copy = $post->fresh();
        $images = \Mockery::mock(ImageService::class);
        $images->shouldReceive('forPost')->once()->andReturn(null);
        $booster = \Mockery::mock(SeoBooster::class);
        $lock = \Illuminate\Support\Facades\Cache::lock("publish-post:{$post->id}", 60);
        $this->assertTrue($lock->get());
        $this->assertFalse(Publisher::publish($copy, $images, $booster));
        $lock->release();
        $this->assertTrue(Publisher::publish($post, $images, $booster));
        $this->assertFalse(Publisher::publish($copy, $images, $booster));
        $this->assertSame('published', $post->refresh()->status);
    }

    public function test_a_checked_story_is_not_held_for_wording_and_is_published_with_a_note(): void
    {
        // This scenario isolates a non-SEO rule. Supply a passing on-page assessment.
        $this->partialMock(\App\Services\SeoAnalyzer::class)->shouldReceive('reviewedScore')->andReturn(['score' => 91]);
        Setting::put('min_publish_words', '50');
        $post = $this->story();
        $this->assertSame([], PublishGate::failures($post), 'a stock phrase alone does not hold a fact-checked story');
        $this->assertSame(['stock-phrase'], array_keys(PublishGate::wordingNotes($post)));

        $unchecked = $this->story([], 'needs_rewrite');
        $this->assertArrayHasKey('stock-phrase', PublishGate::failures($unchecked), 'an unchecked story still lists it');

        Setting::put('wording_blocks_publish', '1');
        $this->assertSame(['stock-phrase'], array_keys(PublishGate::failures($post)), 'the setting makes wording block again');
        Setting::put('wording_blocks_publish', '0');

        $images = \Mockery::mock(ImageService::class);
        $images->shouldReceive('forPost')->andReturn(null);
        $booster = \Mockery::mock(SeoBooster::class);
        $booster->shouldReceive('boost');
        Publisher::publish($post, $images, $booster);

        $post->refresh();
        $this->assertSame('published', $post->status);
        $this->assertSame(['stock-phrase'], array_keys($post->research_package['wording_notes']['rules']));
        $this->assertTrue(Post::whereNotNull('research_package->wording_notes')->whereKey($post->id)->exists(), 'the admin filter finds it');
        $this->assertTrue(PublishGate::isSoft('person-intro-1'));
        $this->assertFalse(PublishGate::isSoft('faq-1'));
        $this->assertFalse(PublishGate::isSoft('lead-missing'));
    }

    public function test_a_checked_story_with_two_sources_is_complete_at_500_words(): void
    {
        Setting::put('min_publish_words', '600');
        $body = fn (int $n) => '<p>' . trim(str_repeat('Army officials confirmed the execution took place at the prison. ', (int) ceil($n / 10))) . '</p>';

        $two = $this->story(['body' => $body(520)]);
        $this->assertArrayNotHasKey('thin', PublishGate::failures($two), '520 checked words from two sources');

        $short = $this->story(['body' => $body(480)]);
        $this->assertStringContainsString('needs at least 500', PublishGate::failures($short)['thin']);

        $one = $this->story(['body' => $body(520), 'sources' => [['name' => 'CBS News', 'url' => 'https://www.cbsnews.com/a']]]);
        $this->assertArrayHasKey('thin', PublishGate::failures($one), 'one source keeps the full floor');

        $unchecked = $this->story(['body' => $body(520)], 'needs_rewrite');
        $this->assertArrayHasKey('thin', PublishGate::failures($unchecked));
    }

    public function test_a_story_gets_at_most_three_ai_runs(): void
    {
        $this->assertSame(2, StorySynthesizer::MAX_RETRIES);
        $post = $this->story([], 'needs_research');
        $post->forceFill(['web_researched_at' => now()->subHours(2), 'research_package' => ['hold_reason' => 'research stage failed: x']])->save();
        $this->assertTrue(StorySynthesizer::retryDue($post, 30));
        StorySynthesizer::noteRetry($post);
        StorySynthesizer::noteRetry($post);
        $this->assertFalse(StorySynthesizer::retryDue($post, 30), 'two retries used: no fourth run');
    }

    public function test_a_low_value_story_waits_while_a_better_one_is_queued(): void
    {
        $this->story(['status' => 'published', 'published_at' => now()->subMinutes(10), 'queued_at' => null]);
        $low = $this->story(['editorial_score' => 40], 'ready');
        $low->forceFill(['review_status' => null, 'web_researched_at' => null])->save();

        $this->assertFalse(StoryPipeline::lowValueWaits($low), 'nothing better queued: it is written');

        $better = $this->story(['editorial_score' => 70]);
        $better->forceFill(['review_status' => null, 'web_researched_at' => null])->save();
        $this->assertTrue(StoryPipeline::lowValueWaits($low), 'a better story is queued');

        $breaking = $this->story(['editorial_score' => 40, 'is_breaking' => true]);
        $this->assertFalse(StoryPipeline::lowValueWaits($breaking), 'breaking news never waits');

        Post::where('status', 'published')->update(['published_at' => now()->subHours(2)]);
        $this->assertFalse(StoryPipeline::lowValueWaits($low), 'a quiet site writes it anyway');
    }
}
