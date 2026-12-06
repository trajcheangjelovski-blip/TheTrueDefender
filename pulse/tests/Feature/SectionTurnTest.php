<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\SectionTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Not only politics: urgent stories first (politics included), then each section's
 * reserved daily slots, then best score. Before, politics always went first, so a
 * politics story scored 0 was taken ahead of a 95-point urgent US story.
 */
class SectionTurnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('category_quotas', json_encode(['politics' => 6, 'us-news' => 4, 'world' => 2, 'story-of-hope' => 1]));
        Setting::put('priority_section', 'politics');
    }

    /** @param array<int,array{0:string,1:int,2:bool}> $stories  [section, score, urgent] */
    private function order(array $stories, array $used, bool $released = false): array
    {
        usort($stories, fn ($a, $b) => SectionTurn::key($a[0], $a[1], $a[2], $used, $released) <=> SectionTurn::key($b[0], $b[1], $b[2], $used, $released));

        return array_map(fn ($s) => $s[0] . ':' . $s[1], $stories);
    }

    public function test_politics_no_longer_wins_on_its_section_alone(): void
    {
        $order = $this->order([['politics', 68, false], ['us-news', 85, false], ['world', 70, false]], ['politics' => 0, 'us-news' => 0, 'world' => 0]);

        $this->assertSame('us-news:85', $order[0], 'all reserves equally open: the best story goes first');
    }

    public function test_an_urgent_or_viral_story_goes_first_from_any_section(): void
    {
        $used = ['politics' => 6, 'us-news' => 0, 'world' => 0];   // politics' reserve already used today

        $this->assertSame('politics:92', $this->order([['us-news', 80, false], ['politics', 92, false]], $used)[0], 'score 90+ counts as viral');
        $this->assertSame('politics:70', $this->order([['us-news', 80, false], ['politics', 70, true]], $used)[0], 'the AI screen called it urgent');
    }

    public function test_the_section_furthest_below_its_reserve_goes_next(): void
    {
        // Politics has 3 of 6 (half used), US News 1 of 4, World 0 of 2.
        $used = ['politics' => 3, 'us-news' => 1, 'world' => 0, 'story-of-hope' => 0];
        $order = $this->order([['politics', 88, false], ['us-news', 80, false], ['world', 60, false]], $used);

        $this->assertSame(['world:60', 'us-news:80', 'politics:88'], $order);
    }

    public function test_a_weak_story_does_not_fill_a_reserved_slot(): void
    {
        $order = $this->order([['story-of-hope', 10, false], ['politics', 55, false]], ['politics' => 6, 'story-of-hope' => 0]);

        $this->assertSame('politics:55', $order[0], 'a 10-point quiz does not take the Story of Hope slot');
    }

    public function test_once_reserves_are_used_or_released_the_best_story_wins_with_a_small_politics_bonus(): void
    {
        $full = ['politics' => 6, 'us-news' => 4, 'world' => 2, 'story-of-hope' => 1];
        $this->assertSame('politics:75', $this->order([['us-news', 80, false], ['politics', 75, false]], $full)[0], '75 + 10 beats 80');
        $this->assertSame('us-news:89', $this->order([['us-news', 89, false], ['politics', 75, false]], $full)[0]);

        // After the release time (20:00 New York) reserves no longer apply.
        $this->assertSame('politics:75', $this->order([['world', 70, false], ['politics', 75, false]], ['politics' => 6, 'world' => 0], released: true)[0]);
    }

    public function test_research_is_not_held_back_when_there_is_no_daily_cap(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Console/Commands/PostsSynthesize.php');
        $this->assertStringContainsString('\App\Support\DailyCap::cap() <= 0', $src);
        $this->assertStringContainsString('SectionTurn::key(', file_get_contents(dirname(__DIR__, 2) . '/app/Services/IngestService.php'));
    }
}
