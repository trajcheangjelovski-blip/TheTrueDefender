<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Support\StoryRank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The homepage top story is chosen by the AI ranking, not by an old "featured" flag:
 * on 6 Dec a two-day-old featured post kept the top spot over a new 88-point story.
 */
class TopStoriesTest extends TestCase
{
    use RefreshDatabase;

    private function makePost(string $cat, array $over): Post
    {
        $c = Category::firstOrCreate(['slug' => $cat], ['name' => ucfirst($cat)]);

        return Post::create($over + ['slug' => 'p-' . uniqid(), 'body' => '<p>Report.</p>', 'category_id' => $c->id, 'status' => 'published']);
    }

    public function test_the_best_ranked_recent_story_leads_and_old_featured_posts_do_not(): void
    {
        $old = $this->makePost('politics', ['title' => 'Old featured', 'is_featured' => true, 'editorial_score' => 78,
            'published_at' => now()->subDays(2), 'source_published_at' => now()->subDays(2)]);
        $minor = $this->makePost('us-news', ['title' => 'Minor new', 'editorial_score' => 40,
            'published_at' => now()->subMinutes(10), 'source_published_at' => now()->subMinutes(30)]);
        $big = $this->makePost('politics', ['title' => 'Big new', 'editorial_score' => 88, 'review_status' => 'ready',
            'published_at' => now()->subMinutes(30), 'source_published_at' => now()->subHour()]);
        $opinion = $this->makePost('opinion', ['title' => 'Column', 'published_at' => now()->subMinutes(5)]);

        $top = StoryRank::topStories(5);

        $this->assertSame($big->id, $top->first()->id, 'highest AI rank first, not the newest or the featured one');
        $this->assertSame([$big->id, $minor->id, $old->id], $top->take(3)->pluck('id')->all());
        $this->assertSame($opinion->id, $top->last()->id, 'an opinion column only fills a remaining place');
    }

    public function test_the_homepage_leads_with_the_top_ranked_story(): void
    {
        $this->makePost('politics', ['title' => 'Old featured story', 'is_featured' => true, 'editorial_score' => 78,
            'published_at' => now()->subDays(2), 'source_published_at' => now()->subDays(2)]);
        $this->makePost('politics', ['title' => 'Admiral warns about space weapon', 'editorial_score' => 88,
            'published_at' => now()->subMinutes(30), 'source_published_at' => now()->subHour()]);

        $featured = $this->get('/')->assertOk()->viewData('featured');

        $this->assertSame('Admiral warns about space weapon', $featured->first()->title);
    }
}
