<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\EditorialPipeline;
use App\Support\StoryPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One story at a time must not mean one STUCK story at a time. On 6 Dec two stories each
 * stopped new stories for 3 hours: one with too few sources that was never marked as tried,
 * and one "ready" story the publish gate rejected.
 */
class StoryQueueFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        // 3 p.m. in New York: inside the publishing window.
        Carbon::setTestNow(Carbon::parse('2026-12-06 15:00:00', 'America/New_York')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function queued(array $over = []): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics']);

        return Post::create($over + [
            'title' => 'Lawmaker announces retirement', 'slug' => 'story-' . uniqid(), 'body' => '<p>Report.</p>',
            'category_id' => $cat->id, 'status' => 'draft', 'source_url' => 'https://example.com/a',
            'queued_at' => now()->subMinutes(20), 'editorial_score' => 80,
        ]);
    }

    public function test_a_story_with_too_few_sources_is_held_for_retry_and_does_not_block_the_queue(): void
    {
        $post = $this->queued();
        $this->assertSame($post->id, StoryPipeline::storyInProgress()?->id, 'an unresearched story is the one in progress');

        $pipeline = \Mockery::mock(EditorialPipeline::class)->makePartial();
        $pipeline->shouldReceive('gatherSources')->andReturn([['name' => 'Example', 'url' => 'https://example.com/a', 'text' => 'One report.']]);

        $why = $pipeline->processDraft($post, 2);

        $this->assertStringContainsString('only 1 usable source(s)', $why);
        $post->refresh();
        $this->assertSame('needs_research', $post->review_status);
        $this->assertNotNull($post->web_researched_at);
        $this->assertNull(StoryPipeline::storyInProgress(), 'the next story can be picked up');

        // The AI does not re-run it blindly after 30 minutes; only when a free re-check
        // (posts:reverify, a web search) finds a new source (7 Dec).
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertFalse(\App\Services\StorySynthesizer::retryDue($post->fresh(), 30));
        \App\Support\SourcePolicy::saveRecheckState($post, ['checks' => 1, 'found_at' => now()->toIso8601String(), 'found' => ['cbsnews.com']]);
        $this->assertTrue(\App\Services\StorySynthesizer::retryDue($post->fresh(), 30));
    }

    public function test_a_ready_story_the_publish_gate_rejects_does_not_block_the_queue(): void
    {
        // Fact-checked "ready", but its source is 8 hours old: it can never publish.
        $this->queued(['review_status' => 'ready', 'web_researched_at' => now()->subHours(2),
            'source_published_at' => now()->subHours(8)]);

        $this->assertNull(StoryPipeline::storyInProgress());
        $this->assertNull(StoryPipeline::holdIngest());
    }

    public function test_the_story_writer_does_not_start_in_the_same_minute_as_the_other_story_steps(): void
    {
        $at = [];
        foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $e) {
            foreach (['posts:synthesize', 'posts:research', 'posts:fix-drafts --reprocess-hours=3'] as $cmd) {
                if (str_contains((string) $e->command, $cmd)) {
                    $at[$cmd] = $e->expression;
                }
            }
        }
        $this->assertSame('1-59/2 * * * *', $at['posts:synthesize']);   // a new story waits ~2 min, not 10
        $this->assertSame('5,20,35,50 * * * *', $at['posts:research']);
        $this->assertSame('2-59/5 * * * *', $at['posts:fix-drafts --reprocess-hours=3']);
    }

    public function test_a_step_can_wait_for_the_lock_and_gives_up_after_its_wait(): void
    {
        Carbon::setTestNow();   // a lock wait needs a running clock
        $other = \Illuminate\Support\Facades\Cache::lock('story-pipeline', 60);
        $this->assertTrue($other->get());
        $ran = false;
        $this->assertFalse(StoryPipeline::exclusive('test', function () use (&$ran) { $ran = true; }, 1));
        $this->assertFalse($ran);
        $other->release();
        $this->assertTrue(StoryPipeline::exclusive('test', function () use (&$ran) { $ran = true; }, 1));
        $this->assertTrue($ran);
    }

    public function test_freshness_updates_wait_while_a_new_story_is_queued(): void
    {
        $post = $this->queued();
        $this->artisan('posts:research --dry')->expectsOutputToContain("Story #{$post->id} is waiting to be written")->assertSuccessful();
    }
}
