<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\IngestSource;
use App\Models\Post;
use App\Models\Setting;
use App\Support\QuizAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The external editorial worker → /api/publish bridge: token auth, the publish
 * gate still having the last word, the SEO floor, and draft vs publish.
 * No real network traffic.
 */
class PublishApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();                 // no social / push jobs
        Http::preventStrayRequests();  // any real network call fails the test
        Category::create(['name' => 'US News', 'slug' => 'us-news']);
        Category::create(['name' => 'Opinion', 'slug' => 'opinion']);
        Setting::put('min_publish_words', '120');
        Setting::put('min_sources_to_publish', '2');
        Setting::put('publish_api_token', 'test-token');
    }

    private function body(int $paragraphs = 8): string
    {
        $out = '';
        for ($i = 1; $i <= $paragraphs; $i++) {
            $out .= "<p>State officials confirmed on Tuesday that inspectors finished reviewing bridge number {$i} "
                .'and reopened the crossing to traffic after a detailed safety assessment that morning.</p>';
        }

        return $out;
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'State reopens inspected bridges after storm review',
            'body' => $this->body(),
            'category' => 'us-news',
            'excerpt' => 'Crossings reopened after safety checks.',
            'fact_checked' => true,
            'seo_score' => 92,
            'status' => 'publish',
            'sources' => [
                ['name' => 'Reuters', 'url' => 'https://www.reuters.com/world/story-a'],
                ['name' => 'Associated Press', 'url' => 'https://apnews.com/article/story-b'],
            ],
        ], $overrides);
    }

    private function publishRequest(array $payload, string $token = 'test-token')
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/publish', $payload);
    }

    public function test_requests_without_a_valid_token_are_rejected(): void
    {
        $this->postJson('/api/publish', $this->validPayload())->assertStatus(401);
        $this->publishRequest($this->validPayload(), 'wrong-token')->assertStatus(401);
    }

    public function test_health_probe_passes_with_a_valid_token(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer test-token'])
            ->getJson('/api/health')
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_a_clean_article_is_created_and_published(): void
    {
        $res = $this->publishRequest($this->validPayload())->assertStatus(201);

        $res->assertJson(['published' => true, 'status' => 'published', 'seo_score' => 92]);
        $this->assertDatabaseHas('posts', [
            'slug' => $res->json('slug'),
            'status' => 'published',
            'review_status' => 'ready',
        ]);
    }

    public function test_an_article_below_the_source_bar_is_held_as_a_draft(): void
    {
        $payload = $this->validPayload([
            'sources' => [['name' => 'Reuters', 'url' => 'https://www.reuters.com/world/only-one']],
        ]);

        $res = $this->publishRequest($payload)->assertStatus(202);

        $res->assertJson(['published' => false, 'status' => 'draft']);
        $this->assertArrayHasKey('single-source', $res->json('failures'));
        $this->assertDatabaseHas('posts', ['slug' => $res->json('slug'), 'status' => 'draft']);
    }

    public function test_the_seo_floor_holds_a_low_score_article_as_a_draft(): void
    {
        $payload = $this->validPayload(['seo_score' => 55, 'min_seo' => 80]);

        $res = $this->publishRequest($payload)->assertStatus(202);

        $res->assertJson(['published' => false]);
        $this->assertArrayHasKey('low-seo', $res->json('failures'));
    }

    public function test_status_draft_never_publishes(): void
    {
        $res = $this->publishRequest($this->validPayload(['status' => 'draft']))->assertStatus(202);

        $res->assertJson(['published' => false, 'status' => 'draft']);
        $this->assertDatabaseHas('posts', ['slug' => $res->json('slug'), 'status' => 'draft']);
    }

    public function test_an_unknown_category_is_rejected(): void
    {
        $this->publishRequest($this->validPayload(['category' => 'no-such-category']))->assertStatus(404);
    }

    public function test_an_opinion_column_publishes_without_a_fact_check(): void
    {
        $payload = $this->validPayload([
            'category' => 'opinion',
            'fact_checked' => false,
        ]);

        $res = $this->publishRequest($payload)->assertStatus(201);
        $res->assertJson(['published' => true, 'status' => 'published']);
    }

    public function test_the_cap_backstop_holds_a_story_when_enabled(): void
    {
        Setting::put('publish_api_respect_cap', '1');
        Setting::put('daily_publish_cap', '1');       // one news slot for the day…
        $this->publishedPost(0);                      // …already used by this post

        $res = $this->publishRequest($this->validPayload())->assertStatus(202);

        $res->assertJson(['published' => false]);
        $this->assertArrayHasKey('cap-reached', $res->json('failures'));
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer test-token'];
    }

    private function publishedPost(int $i, string $categorySlug = 'us-news'): Post
    {
        $catId = Category::where('slug', $categorySlug)->value('id');

        return Post::create([
            'title' => "Published story number {$i}",
            'slug' => "published-story-{$i}",
            'excerpt' => "A short summary of story {$i} for listings and the quiz.",
            'body' => $this->body(),
            'category_id' => $catId,
            'status' => 'published',
            'published_at' => now()->subHours($i),
            'review_status' => 'ready',
            'source_url' => "https://example.com/story-{$i}",
        ]);
    }

    public function test_plan_reports_the_daily_publishing_state(): void
    {
        Setting::put('daily_publish_cap', '10');

        $this->withHeaders($this->auth())->getJson('/api/plan')
            ->assertOk()
            ->assertJsonStructure(['cap', 'published_today', 'remaining', 'pace_allows', 'sections']);
    }

    public function test_recent_lists_published_stories_for_dedup(): void
    {
        $this->publishedPost(1);

        $this->withHeaders($this->auth())->getJson('/api/recent')
            ->assertOk()
            ->assertJsonFragment(['source_url' => 'https://example.com/story-1']);
    }

    public function test_sources_lists_active_feeds(): void
    {
        IngestSource::create([
            'name' => 'Example Wire',
            'feed_url' => 'https://example.com/feed.xml',
            'category_id' => Category::where('slug', 'us-news')->value('id'),
            'is_active' => true,
        ]);
        IngestSource::create([
            'name' => 'Disabled Feed',
            'feed_url' => 'https://example.com/off.xml',
            'category_id' => Category::where('slug', 'us-news')->value('id'),
            'is_active' => false,
        ]);

        $this->withHeaders($this->auth())->getJson('/api/sources')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Example Wire'])
            ->assertJsonMissing(['name' => 'Disabled Feed']);
    }

    public function test_quiz_can_be_stored_from_enough_recent_stories(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->publishedPost($i);
        }

        $questions = [];
        for ($i = 0; $i < 5; $i++) {
            $questions[] = [
                'question' => "Which story covered topic {$i}?",
                'options' => ['Alpha', 'Bravo', 'Charlie', 'Delta'],
                'answer' => $i % 4,
                'explain' => "Because story {$i} said so.",
            ];
        }

        $this->withHeaders($this->auth())
            ->postJson('/api/quiz', ['questions' => $questions])
            ->assertStatus(201)
            ->assertJson(['ok' => true]);

        $this->assertTrue(QuizAvailability::available());
    }

    public function test_quiz_is_rejected_without_enough_stories(): void
    {
        $this->publishedPost(1);

        $questions = array_fill(0, 5, [
            'question' => 'Q?',
            'options' => ['A', 'B', 'C', 'D'],
            'answer' => 0,
            'explain' => 'Because.',
        ]);

        $this->withHeaders($this->auth())
            ->postJson('/api/quiz', ['questions' => $questions])
            ->assertStatus(422);
    }
}
