<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Rewriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 7 Dec: the ingest rewrite wrote a full-length article and, when it fell under the publish floor (600 words),
 * made a second "expand" call - about 2 minutes of GPU per story - and the editorial writer then replaced it.
 * Now ingest asks for one short first draft (headline, section, tags, flags, SEO, FAQs and ~150 words).
 */
class IngestFirstDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_ingest_makes_one_short_first_draft_call_and_never_expands_it(): void
    {
        Setting::put('openai_key', 'test');
        Setting::put('min_publish_words', '600');
        Setting::put('article_takeaways', '1');
        $calls = [];
        Http::fake(['*' => function ($request) use (&$calls) {
            $calls[] = $request->data();

            return Http::response(['choices' => [['message' => ['content' => json_encode([
                'title' => 'County reopens river bridge', 'excerpt' => 'The county reopened the bridge.', 'social_text' => 'Bridge open.',
                'body' => '<p>The county reopened the river bridge on Friday after repairs.</p>', 'category' => 'us-news', 'tags' => ['Bridges'],
                'faqs' => [], 'is_breaking' => false, 'is_top_story' => false, 'is_trending' => false,
                'focus_keyword' => 'river bridge', 'meta_title' => 'River bridge reopens', 'meta_description' => 'The county reopened the river bridge.',
            ])]]]]);
        }]);

        $out = app(Rewriter::class)->rewrite(['title' => 'Bridge', 'link' => 'https://county.gov/n', 'summary' => 'Reopened.',
            'full_text' => str_repeat('County crews reopened the river bridge on Friday after weeks of repairs. ', 60)],
            'US News', 'County', [['slug' => 'us-news', 'name' => 'US News']]);

        $this->assertCount(1, $calls);                                            // no follow-up expand call
        $this->assertSame('County reopens river bridge', $out['title']);
        $system = $calls[0]['messages'][0]['content'];
        $this->assertStringContainsString('SHORT factual first draft', $system);
        $this->assertStringNotContainsString('a complete original news article', $system);
        $this->assertArrayNotHasKey('takeaways', $calls[0]['response_format']['json_schema']['schema']['properties']);
    }
}
