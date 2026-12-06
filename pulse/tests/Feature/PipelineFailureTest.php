<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\EditorialPipeline;
use App\Services\StorySynthesizer;
use App\Services\WebResearcher;
use App\Support\StoryPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One failed story must not stop publishing; many failures in a row pause the pipeline.
 */
class PipelineFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-06 15:00:00', 'America/New_York')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function queued(int $score): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics']);

        return Post::create([
            'title' => "Story {$score}", 'slug' => 'story-' . uniqid(), 'body' => '<p>Report.</p>',
            'category_id' => $cat->id, 'status' => 'draft', 'source_url' => 'https://example.com/' . $score,
            'queued_at' => now()->subMinutes(20), 'editorial_score' => $score,
        ]);
    }

    private function synth(bool $crash): StorySynthesizer
    {
        $researcher = \Mockery::mock(WebResearcher::class);
        $researcher->shouldReceive('enabled')->andReturn(true);
        $pipeline = \Mockery::mock(EditorialPipeline::class);
        $crash
            ? $pipeline->shouldReceive('processDraft')->andThrow(new \RuntimeException('cURL error 28: timed out'))
            : $pipeline->shouldReceive('processDraft')->andReturn(null);

        return new StorySynthesizer($researcher, $pipeline);
    }

    public function test_a_story_that_keeps_crashing_is_set_aside_and_the_next_story_goes_ahead(): void
    {
        $bad = $this->queued(95);
        $next = $this->queued(80);

        $this->assertStringStartsWith('failed:', $this->synth(true)->synthesize($bad, 2));
        $this->assertSame($bad->id, StoryPipeline::storyInProgress()?->id, 'one crash: it is tried once more');

        $this->synth(true)->synthesize($bad->fresh(), 2);
        $this->assertSame('needs_research', $bad->fresh()->review_status);
        $this->assertSame($next->id, StoryPipeline::storyInProgress()?->id, 'two crashes: the next story goes ahead');
        $this->assertNull(StoryPipeline::paused(), 'two failures do not stop anything');
    }

    public function test_many_failures_in_a_row_pause_the_pipeline_and_a_success_resets_the_count(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->synth(true)->synthesize($this->queued(50 + $i), 2);
        }
        $this->assertNull(StoryPipeline::paused());
        $this->synth(false)->synthesize($this->queued(60), 2);   // a success resets the count

        for ($i = 1; $i <= 5; $i++) {
            $this->synth(true)->synthesize($this->queued(70 + $i), 2);
        }
        $this->assertNotNull(StoryPipeline::paused());
        $this->assertNotNull(StoryPipeline::holdIngest());
        $ran = false;
        $this->assertFalse(StoryPipeline::exclusive('test', function () use (&$ran) { $ran = true; }));
        $this->assertFalse($ran, 'no AI work while paused');

        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertNull(StoryPipeline::paused(), 'it tries again after 30 minutes');
    }
}
