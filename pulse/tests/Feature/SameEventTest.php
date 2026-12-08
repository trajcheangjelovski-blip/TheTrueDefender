<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\Deduplicator;
use App\Support\FinalCheck;
use App\Support\SameEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec 2026, #126/#140: two articles about the same DHS statement on the same killing went live because the AI
 * described the place and event type in different words (different event keys), and the later one's development
 * was dated a day later. Same event = same key, or same dates and the same event in other words; a later date alone
 * is not a new development.
 */
class SameEventTest extends TestCase
{
    use RefreshDatabase;

    /** Fake embeddings: texts that share a topic word get near-identical vectors. */
    private function embeddings(): void
    {
        app()->instance(Deduplicator::class, new class extends Deduplicator
        {
            public function __construct() {}

            public function embed(string $text): ?array
            {
                $t = strtolower($text);
                $v = [
                    str_contains($t, 'police chief') ? 1.0 : 0.0,
                    str_contains($t, 'hoa') ? 1.0 : 0.0,
                    str_contains($t, 'dhs') || str_contains($t, 'illegal alien') ? 1.0 : 0.0,
                    str_contains($t, 'convictions') ? 1.0 : 0.0,
                    0.05,
                ];

                return $v;
            }
        });
        SameEvent::flush();
    }

    private function package(string $where, string $type, string $development, string $devDate, string $what = 'Elko New Market police chief Craig Bell was shot and killed outside his home.'): array
    {
        $event = ['title' => 'Minnesota police chief killed', 'what_happened' => $what, 'where' => $where, 'event_type' => $type,
            'event_date' => '2026-12-04', 'who' => ['Craig Bell', 'Jesdel Rabin Rodriguez Nicolas']];

        return ['event' => $event, 'event_key' => \App\Services\ResearchAnalyst::eventKey($event),
            'latest_development' => ['date' => $devDate, 'summary' => $development]];
    }

    private function story(array $package, string $status = 'published', string $review = 'ready'): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);
        $post = Post::create(['title' => 'Story ' . uniqid(), 'slug' => 'p-' . uniqid(), 'body' => '<p>x</p>', 'category_id' => $cat->id,
            'status' => $status, 'published_at' => $status === 'published' ? now()->subHour() : null, 'queued_at' => $status === 'draft' ? now() : null,
            'source_url' => 'https://www.cbsnews.com/a', 'push_notified_at' => now(), 'social_posted_at' => now()]);
        $post->forceFill(['review_status' => $review, 'research_package' => $package, 'event_key' => $package['event_key'],
            'event_date' => $package['event']['event_date']])->save();

        return $post;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->embeddings();
    }

    public function test_the_same_event_in_other_words_with_the_same_development_is_a_duplicate(): void
    {
        $first = $this->story($this->package('Kingfield neighborhood, Minneapolis, Minnesota', 'Homicide / Law enforcement shooting',
            'DHS Secretary Markwayne Mullin said the suspect is in the country illegally.', '2026-12-07'));
        $second = $this->package('South Minneapolis, outside Chief Bell\'s home', 'Homicide / Police Shooting',
            'DHS labeled the suspect a criminal illegal alien and ICE lodged a detainer.', '2026-12-08');
        $this->assertNotSame($first->event_key, $second['event_key'], 'the AI wrote place and type differently');

        $hit = SameEvent::covering(new Post, $second);
        $this->assertSame($first->id, $hit['post']->id ?? null, 'a later date alone is not a new development');
        $this->assertStringContainsString('Same event already covered by #' . $first->id, $hit['reason']);
    }

    public function test_a_genuinely_new_development_of_the_same_event_may_be_an_update(): void
    {
        $this->story($this->package('Kingfield, Minneapolis', 'Homicide', 'Records show the suspect had 11 prior convictions.', '2026-12-07'));
        $update = $this->package('South Minneapolis', 'Police shooting', 'DHS said the suspect is a criminal illegal alien.', '2026-12-08');
        $this->assertNull(SameEvent::covering(new Post, $update));

        // ...but not when the development is not later.
        $sameDay = $this->package('South Minneapolis', 'Police shooting', 'DHS said the suspect is a criminal illegal alien.', '2026-12-07');
        $this->assertNotNull(SameEvent::covering(new Post, $sameDay));
    }

    public function test_a_different_event_on_the_same_day_is_not_a_duplicate(): void
    {
        $this->story($this->package('Minneapolis', 'Homicide', 'DHS statement.', '2026-12-07'));
        $other = $this->package('Sherrills Ford, North Carolina', 'Foreclosure', 'Residents fear losing their homes.', '2026-12-07',
            'An HOA raised monthly fees to $2,500.');
        $other['event']['title'] = 'HOA fee increase';
        $this->assertNull(SameEvent::covering(new Post, $other));
    }

    public function test_archived_and_rejected_stories_do_not_count(): void
    {
        $pkg = $this->package('Minneapolis', 'Homicide', 'DHS statement.', '2026-12-07');
        $this->story($pkg, 'archived');
        $this->story($pkg, 'draft', 'rejected');
        $this->assertNull(SameEvent::covering(new Post, $pkg));
    }

    public function test_the_final_check_takes_a_repeat_out_of_the_queue(): void
    {
        $this->story($this->package('Kingfield, Minneapolis', 'Homicide / Law enforcement shooting', 'DHS says the suspect is illegal.', '2026-12-07'));
        $draft = $this->story($this->package('South Minneapolis', 'Homicide / Police Shooting', 'DHS calls him a criminal illegal alien.', '2026-12-08'), 'draft');

        $fails = FinalCheck::failures($draft);
        $this->assertArrayHasKey('same-event', $fails);
        $draft->refresh();
        $this->assertSame('rejected', $draft->review_status);
        $this->assertNull($draft->queued_at);
    }

    public function test_without_embeddings_only_the_exact_key_matches(): void
    {
        app()->instance(Deduplicator::class, new class extends Deduplicator
        {
            public function __construct() {}

            public function embed(string $text): ?array
            {
                return null;
            }
        });
        SameEvent::flush();
        $pkg = $this->package('Minneapolis', 'Homicide', 'DHS statement.', '2026-12-07');
        $this->story($pkg);
        $this->assertNotNull(SameEvent::covering(new Post, $pkg));
        $this->assertNull(SameEvent::covering(new Post, $this->package('South Minneapolis', 'Police shooting', 'DHS statement.', '2026-12-07')));
    }
}
