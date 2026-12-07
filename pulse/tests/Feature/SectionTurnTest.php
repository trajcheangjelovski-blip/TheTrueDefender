<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Support\SectionPace;
use App\Support\SectionTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 7 Dec 2026: viral stories (90+) first in section order Politics → US News → World →
 * Story of Hope; everything else by score + section bonus (6 / 4 / 2 / 0). World waits
 * 3 hours and Story of Hope 6 hours between posts unless the story is viral; World may
 * post 8 times a day and Story of Hope 4.
 */
class SectionTurnTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,Category> */
    private array $cat = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['politics' => 'Politics', 'us-news' => 'US News', 'world' => 'World', 'story-of-hope' => 'Story of Hope'] as $slug => $name) {
            $this->cat[$slug] = Category::create(['name' => $name, 'slug' => $slug]);
        }
        Carbon::setTestNow(Carbon::now('America/New_York')->startOfDay()->setTime(14, 0)->utc());
    }

    /** @param array<int,array{0:string,1:int}> $stories  [section, score] */
    private function first(array $stories): string
    {
        usort($stories, fn ($a, $b) => SectionTurn::key($a[0], $a[1]) <=> SectionTurn::key($b[0], $b[1]));

        return $stories[0][0] . ':' . $stories[0][1];
    }

    private function story(string $slug, int $minutesAgo, string $status = 'published', array $extra = []): Post
    {
        return Post::create(array_merge([
            'title' => "{$slug} story " . uniqid(), 'slug' => "{$slug}-" . uniqid(), 'body' => '<p>Report.</p>',
            'category_id' => $this->cat[$slug]->id, 'status' => $status,
            'published_at' => $status === 'published' ? now()->subMinutes($minutesAgo) : null,
            'push_notified_at' => now(), 'social_posted_at' => now(),
        ], $extra));
    }

    public function test_viral_stories_go_first_in_section_order(): void
    {
        $this->assertSame('politics:90', $this->first([['world', 90], ['politics', 90]]));
        $this->assertSame('us-news:90', $this->first([['world', 95], ['us-news', 90]]), 'both viral: section order before score');
        $this->assertSame('world:91', $this->first([['story-of-hope', 99], ['world', 91]]));
    }

    public function test_a_viral_story_beats_a_non_viral_one_from_any_section(): void
    {
        $this->assertSame('world:90', $this->first([['politics', 80], ['world', 90]]));
        $this->assertSame('story-of-hope:92', $this->first([['politics', 89], ['story-of-hope', 92]]));
    }

    public function test_other_stories_rank_by_score_plus_section_bonus(): void
    {
        $this->assertSame('politics:82', $this->first([['world', 85], ['politics', 82]]), '88 vs 87');
        $this->assertSame('world:85', $this->first([['world', 85], ['politics', 80]]), '87 vs 86');
        $this->assertSame('story-of-hope:76', $this->first([['us-news', 70], ['story-of-hope', 76]]), '74 vs 76');
    }

    public function test_world_waits_three_hours_and_story_of_hope_six(): void
    {
        $this->story('world', 120);
        $this->story('story-of-hope', 300);

        $this->assertNotNull(SectionPace::blocked('world', 80));
        $this->assertStringContainsString('3h', SectionPace::blocked('world', 80));
        $this->assertNotNull(SectionPace::blocked('story-of-hope', 80));
        $this->assertNull(SectionPace::blocked('politics', 60), 'politics may post any time');
        $this->assertNull(SectionPace::blocked('us-news', 60));

        Carbon::setTestNow(now()->addMinutes(61));   // World 3h 1m, Story of Hope 6h 1m
        $this->assertNull(SectionPace::blocked('world', 80));
        $this->assertNull(SectionPace::blocked('story-of-hope', 80));
    }

    public function test_a_viral_story_skips_the_wait_but_not_the_daily_maximum(): void
    {
        $this->story('world', 30);
        $this->assertNull(SectionPace::blocked('world', 90));

        for ($i = 0; $i < 7; $i++) {
            $this->story('world', 40 + $i);
        }
        $this->assertStringContainsString('8 posts today', SectionPace::blocked('world', 99));
    }

    public function test_a_story_being_written_counts_when_picking_but_not_when_publishing(): void
    {
        $this->story('world', 0, 'draft', ['queued_at' => now()->subMinutes(20), 'source_url' => 'https://example.com/a']);

        $this->assertNotNull(SectionPace::blocked('world', 80, countWriting: true), 'no second World story while one is being written');
        $this->assertNull(SectionPace::blocked('world', 80), 'two waiting drafts must not block each other');
    }

    public function test_settings_change_the_rules(): void
    {
        \App\Models\Setting::put('section_gap_hours', json_encode(['world' => 1]));
        \App\Models\Setting::put('section_rank_bonus', json_encode(['world' => 20]));
        $this->story('world', 70);

        $this->assertNull(SectionPace::blocked('world', 60));
        $this->assertSame(6.0, SectionPace::gapHours('story-of-hope'), 'unsaved sections keep their default');
        $this->assertSame('world:75', $this->first([['politics', 85], ['world', 75]]), '95 vs 91');
    }

    public function test_every_step_uses_the_new_rules(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString('SectionPace::blocked($slug, (int) $r->editorial_score, countWriting: true)', file_get_contents("{$root}/app/Services/IngestService.php"));
        $this->assertStringContainsString('SectionPace::blocked(', file_get_contents("{$root}/app/Console/Commands/PostsSynthesize.php"));
        $this->assertStringContainsString('SectionPace::blocked(', file_get_contents("{$root}/app/Console/Commands/PostsPromoteQueued.php"));
        $this->assertStringContainsString('SectionPace::blocked(', file_get_contents("{$root}/app/Support/StoryPipeline.php"));
        $this->assertStringContainsString('\App\Support\DailyCap::cap() <= 0', file_get_contents("{$root}/app/Console/Commands/PostsSynthesize.php"));
    }
}
