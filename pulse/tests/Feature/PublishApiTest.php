<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Setting;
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
}
