<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\WebResearcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearxngSearchTest extends TestCase
{
    use RefreshDatabase;

    private function search(string $query): array
    {
        $r = app(WebResearcher::class);
        $m = new \ReflectionMethod($r, 'searchResults');

        return $m->invoke($r, $query, 8);
    }

    public function test_searxng_is_tried_first_and_brave_is_not_called_when_it_answers(): void
    {
        Setting::put('searxng_url', 'http://searx.test/');
        Setting::put('web_search_key', 'brave-key');
        Http::fake([
            'searx.test/*' => Http::response(['results' => [
                ['title' => 'A', 'url' => 'https://apnews.com/a'],
                ['title' => 'A again', 'url' => 'https://apnews.com/a'],
                ['title' => 'B', 'url' => 'https://www.reuters.com/b'],
            ]]),
            'api.search.brave.com/*' => Http::response(['web' => ['results' => [['title' => 'X', 'url' => 'https://x.test/']]]]),
        ]);
        WebResearcher::$requests = 0;

        $found = $this->search('Tohono O\'odham Nation cancels border talks');

        $this->assertSame(['https://apnews.com/a', 'https://www.reuters.com/b'], array_column($found, 'url'));   // de-duplicated
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.search.brave.com'));
        Http::assertSent(fn ($req) => str_starts_with($req->url(), 'http://searx.test/search') && $req['format'] === 'json');
        $this->assertSame(0, WebResearcher::$requests);   // no paid request counted
    }

    public function test_brave_is_the_fallback_when_searxng_returns_nothing(): void
    {
        Setting::put('searxng_url', 'http://searx.test');
        Setting::put('web_search_key', 'brave-key');
        Http::fake([
            'searx.test/*' => Http::response(['results' => []]),
            'api.search.brave.com/*' => Http::response(['web' => ['results' => [['title' => 'X', 'url' => 'https://x.test/a']]]]),
        ]);
        WebResearcher::$requests = 0;

        $this->assertSame(['https://x.test/a'], array_column($this->search('some story'), 'url'));
        $this->assertSame(1, WebResearcher::$requests);
    }

    public function test_searxng_alone_enables_research_without_a_paid_key(): void
    {
        $r = app(WebResearcher::class);
        $this->assertFalse($r->enabled());

        Setting::put('searxng_url', 'http://searx.test');
        Http::fake(['searx.test/*' => Http::response(['results' => [['title' => 'A', 'url' => 'https://apnews.com/a']]])]);

        $this->assertTrue($r->enabled());
        $this->assertSame(['https://apnews.com/a'], array_column($this->search('story'), 'url'));
    }
}
