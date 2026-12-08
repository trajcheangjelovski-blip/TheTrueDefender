<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Services\ArticleFetcher;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\Rewriter;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec: a fact-checked "ready" story held only for wording or length gets ONE rescue round (a writer fix pass + a
 * fact-check) instead of being held for good after ~5 AI calls. The new version is used only if it passes both.
 */
class RescueRoundTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '<p>The Army carried out the execution at Fort Leavenworth on Saturday afternoon, sources said.</p>'
        . '<p>Lawyers for the condemned man had asked a lower court in Kansas to halt the execution on Friday night. '
        . 'Courts denied the last-minute requests to stop the execution before it went ahead as scheduled.</p>'
        . '<p>Acting Army Secretary Adam Telle announced the time of death to reporters gathered outside the prison gates.</p>';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::put('wording_blocks_publish', '1');   // these tests are about the wording rules themselves
        Queue::fake();
        Http::preventStrayRequests();
        Setting::put('min_sources_to_publish', '1');
        Setting::put('min_publish_words', '50');
        $fetcher = \Mockery::mock(ArticleFetcher::class);
        $fetcher->shouldReceive('extract')->andReturn(['text' => str_repeat('The Army carried out the execution at Fort Leavenworth on Saturday. ', 20), 'image' => null, 'published_at' => null]);
        $this->app->instance(ArticleFetcher::class, $fetcher);
    }

    private function held(): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);

        $post = Post::create([
            'title' => 'Army carries out first military execution in decades at Fort Leavenworth', 'slug' => 'army-' . uniqid(),
            'excerpt' => 'Acting Army Secretary Adam Telle announced the time of death outside the prison gates.',
            'body' => self::BODY, 'category_id' => $cat->id, 'status' => 'draft', 'queued_at' => now()->subMinutes(40),
            'source_url' => 'https://www.cbsnews.com/a', 'source_published_at' => now()->subMinutes(60),
            'sources' => [['name' => 'CBS News', 'url' => 'https://www.cbsnews.com/a']], 'editorial_score' => 80,
            'push_notified_at' => now(), 'social_posted_at' => now(),
        ]);
        $post->forceFill(['review_status' => 'ready', 'fact_check' => ['verdict' => 'ready', 'unverified' => [], 'issues' => []],
            'research_package' => ['event' => ['who' => ['Adam Telle (Acting Army Secretary)']]]])->save();

        return $post;
    }

    private function fc(string $verdict): array
    {
        return ['verdict' => $verdict, 'claims_checked' => 6, 'issues' => [], 'unverified' => [], 'critical' => 0,
            'source_conflicts' => [], 'source_support' => [], 'sensitive' => false, 'summary' => ''];
    }

    private function writerReturns(string $body, string $verdict): void
    {
        $writer = \Mockery::mock(Rewriter::class)->makePartial();
        $writer->shouldReceive('writeArticle')->once()->andReturn([
            'headline' => 'Army carries out first military execution in decades at Fort Leavenworth', 'excerpt' => 'Acting Army Secretary Adam Telle announced the time of death outside the prison gates.',
            'body' => $body, 'story_type' => 'crime', 'meta_title' => 'M', 'meta_description' => 'D', 'takeaways' => [], 'corrections' => [], 'change_summary' => '',
        ]);
        $this->app->instance(Rewriter::class, $writer);
        $checker = \Mockery::mock(FactChecker::class);
        $checker->shouldReceive('check')->once()->andReturn($this->fc($verdict));
        $this->app->instance(FactChecker::class, $checker);
    }

    public function test_a_held_ready_story_is_rewritten_once_and_passes(): void
    {
        $post = $this->held();
        $this->assertSame(['stock-phrase'], array_keys(PublishGate::failures($post)), 'held only for a stock phrase the code cannot fix');
        $clean = str_replace('sources said.', 'Army officials said.', self::BODY);
        $this->writerReturns($clean, 'ready');

        $this->assertNull(app(EditorialPipeline::class)->rescue($post));

        $post->refresh();
        $this->assertSame($clean, $post->body);
        $this->assertSame([], PublishGate::failures($post));
        $this->assertNotEmpty($post->research_package['rescue']);
        $this->assertSame('rescue round already used', app(EditorialPipeline::class)->rescue($post), 'only one rescue round per story');
    }

    public function test_a_rewrite_that_fails_the_fact_check_is_not_used(): void
    {
        $post = $this->held();
        $this->writerReturns(str_replace('sources said.', 'Army officials said.', self::BODY), 'needs_rewrite');

        $this->assertStringContainsString('did not pass the fact-check', app(EditorialPipeline::class)->rescue($post));

        $post->refresh();
        $this->assertSame(self::BODY, $post->body, 'the earlier, checked version stays');
        $this->assertNotEmpty($post->research_package['rescue']);
    }

    public function test_a_story_held_for_sources_or_age_is_not_a_rescue_candidate(): void
    {
        $this->assertFalse(EditorialPipeline::rescuable(['single-source' => 'x', 'stock-phrase' => 'y']));
        $this->assertFalse(EditorialPipeline::rescuable(['stale' => 'x']));
        $this->assertFalse(EditorialPipeline::rescuable(['faq-1' => 'x']));
        $this->assertFalse(EditorialPipeline::rescuable([]));
        $this->assertTrue(EditorialPipeline::rescuable(['thin' => 'x', 'headline-echo' => 'y', 'person-intro' => 'z']));
    }
}
