<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\Deduplicator;
use App\Services\LinkEnricher;
use App\Support\RelatedPosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * 8 Dec 2026: 45 of 49 internal links went to unrelated articles ("Metreweli" -> a CIA/Iran story 12 times,
 * "Trump Tower" -> a Supreme Court case) because the linker was offered the newest articles, not related ones.
 */
class RelatedLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app()->instance(Deduplicator::class, new class extends Deduplicator
        {
            public function __construct() {}

            public function embed(string $text): ?array
            {
                $t = strtolower($text);

                return [str_contains($t, 'hochul') ? 1.0 : 0.0, str_contains($t, 'mi6') ? 1.0 : 0.0, str_contains($t, 'cia') ? 1.0 : 0.0, 0.05];
            }
        });
    }

    private function article(string $title, string $excerpt): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);

        return Post::create(['title' => $title, 'slug' => 'p-' . uniqid(), 'excerpt' => $excerpt, 'body' => '<p>x</p>', 'category_id' => $cat->id,
            'status' => 'published', 'published_at' => now()->subHour(), 'push_notified_at' => now(), 'social_posted_at' => now()]);
    }

    public function test_only_articles_about_the_same_subject_are_offered(): void
    {
        $tax = $this->article('Hochul proposes $3B in tax hikes for child care', 'Gov. Hochul wants higher taxes on top earners.');
        $this->article('CIA director warns on Iran', 'The CIA chief spoke on Iran.');
        $poll = $this->article('Poll: few voters back Hochul tax plan', 'Siena poll on Hochul taxes.');

        $offered = RelatedPosts::for($poll)->map(fn ($r) => $r['post']->id)->all();
        $this->assertSame([$tax->id], $offered);
    }

    public function test_the_linker_keeps_a_fitting_link_once_and_unwraps_wrong_ones(): void
    {
        $tax = $this->article('Hochul proposes $3B in tax hikes for child care', 'Gov. Hochul wants higher taxes on top earners.');
        $cia = $this->article('CIA director warns on Iran', 'The CIA chief spoke on Iran.');
        $candidates = [['title' => $tax->title, 'url' => '/post/' . $tax->slug, 'excerpt' => $tax->excerpt]];

        $html = '<p>Days before <a href="/post/' . $tax->slug . '">Hochul proposed higher taxes</a>, a poll found. '
            . '<a href="/post/' . $tax->slug . '">Hochul</a> again. <a href="/post/' . $tax->slug . '">Siena College</a> ran it. '
            . '<a href="/post/' . $cia->slug . '">Metreweli</a> spoke.</p>';
        $out = app(LinkEnricher::class)->sanitize($html, $candidates, $html);

        $this->assertSame(1, substr_count($out, '/post/' . $tax->slug), 'one link per article, on a fitting phrase');
        $this->assertStringContainsString('">Hochul proposed higher taxes</a>', $out);
        $this->assertStringNotContainsString('/post/' . $cia->slug, $out, 'an article not offered as related is never linked');
        $this->assertStringContainsString('Siena College ran it. Metreweli spoke.', $out, 'the words stay, only the links go');
    }

    public function test_the_related_line_is_the_most_similar_article_or_nothing(): void
    {
        $this->article('CIA director warns on Iran', 'The CIA chief spoke on Iran.');
        $mi6 = $this->article('MI6 chief faces scrutiny', 'Report on the MI6 chief.');
        $this->assertNull(RelatedPosts::fallbackLine($mi6), 'no related article: no Related line');

        $tax = $this->article('Hochul proposes $3B in tax hikes', 'Hochul taxes.');
        $poll = $this->article('Poll on Hochul tax plan', 'Hochul poll.');
        $this->assertStringContainsString(e($tax->title), (string) RelatedPosts::fallbackLine($poll));
    }

    public function test_without_embeddings_nothing_is_linked(): void
    {
        app()->instance(Deduplicator::class, new class extends Deduplicator
        {
            public function __construct() {}

            public function embed(string $text): ?array
            {
                return null;
            }
        });
        $this->article('Hochul proposes $3B in tax hikes', 'Hochul taxes.');
        $poll = $this->article('Poll on Hochul tax plan', 'Hochul poll.');
        $this->assertCount(0, RelatedPosts::for($poll));
        $this->assertNull(RelatedPosts::fallbackLine($poll));
    }
}
