<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Services\EditorialPipeline;
use App\Services\StorySynthesizer;
use App\Services\WebResearcher;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * #65 (6 Dec): the source was 7h old when writing began, so 17 minutes of AI work went to
 * a story the 6h age limit could never let publish. The time is now checked first.
 */
class TooOldToStartTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_story_that_would_pass_the_age_limit_before_it_is_written_is_too_old(): void
    {
        $this->assertNull(PublishGate::tooOldToStart(now()->subHours(5), 'politics'));
        $this->assertNotNull(PublishGate::tooOldToStart(now()->subMinutes(5 * 60 + 40), 'politics'), '5h40 + 30 min of work > 6h');
        $this->assertNotNull(PublishGate::tooOldToStart(now()->subHours(7), 'world'));
        $this->assertNull(PublishGate::tooOldToStart(null, 'politics'), 'no date: the later checks decide');
        $this->assertNull(PublishGate::tooOldToStart(now()->subHours(30), 'story-of-hope'), 'Story of Hope stays current for days');

        Setting::put('story_work_minutes', '0');
        $this->assertNull(PublishGate::tooOldToStart(now()->subMinutes(5 * 60 + 40), 'politics'));
    }

    public function test_the_writer_skips_a_too_old_story_without_any_ai_call(): void
    {
        Queue::fake();
        $cat = Category::firstOrCreate(['slug' => 'world'], ['name' => 'World']);
        $post = Post::create([
            'title' => 'F-16 downed', 'slug' => 'f16-' . uniqid(), 'body' => '<p>Report.</p>', 'category_id' => $cat->id,
            'status' => 'draft', 'source_url' => 'https://example.com/f16', 'queued_at' => now()->subMinutes(5),
            'source_published_at' => now()->subHours(7), 'editorial_score' => 90,
        ]);

        $researcher = \Mockery::mock(WebResearcher::class);
        $researcher->shouldReceive('enabled')->andReturn(true);
        $pipeline = \Mockery::mock(EditorialPipeline::class);
        $pipeline->shouldNotReceive('processDraft');

        $why = (new StorySynthesizer($researcher, $pipeline))->synthesize($post, 2);

        $this->assertStringStartsWith('skipped: too old', $why);
        $post->refresh();
        $this->assertSame('rejected', $post->review_status);
        $this->assertNull($post->queued_at, 'out of the queue');
        $this->assertNull(\App\Support\StoryPipeline::storyInProgress(), 'the next story goes ahead');
    }
}
