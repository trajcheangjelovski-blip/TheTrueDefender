<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\Setting;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Post #63 (6 Dec) was fact-checked and ready but held for 590 of 600 words. A
 * verified story may now be up to 5% short; an unchecked one still needs the full floor.
 */
class WordToleranceTest extends TestCase
{
    use RefreshDatabase;

    private function story(int $words, ?string $review): Post
    {
        return new Post(['title' => 'T', 'body' => '<p>' . str_repeat('word ', $words) . '</p>', 'review_status' => $review]);
    }

    public function test_a_fact_checked_story_may_be_five_percent_short(): void
    {
        $this->assertArrayNotHasKey('thin', PublishGate::failures($this->story(590, 'ready')));
        $this->assertArrayNotHasKey('thin', PublishGate::failures($this->story(570, 'ready')));
        $this->assertArrayHasKey('thin', PublishGate::failures($this->story(569, 'ready')));
    }

    public function test_an_unchecked_story_still_needs_the_full_floor(): void
    {
        $this->assertArrayHasKey('thin', PublishGate::failures($this->story(590, null)));
        $this->assertArrayHasKey('thin', PublishGate::failures($this->story(590, 'needs_research')));
    }

    public function test_the_tolerance_is_a_setting(): void
    {
        Setting::put('publish_words_tolerance_pct', '0');
        $this->assertArrayHasKey('thin', PublishGate::failures($this->story(590, 'ready')));

        Setting::put('publish_words_tolerance_pct', '5');
        $this->assertSame(570, PublishGate::toleratedWords(600));
    }
}
