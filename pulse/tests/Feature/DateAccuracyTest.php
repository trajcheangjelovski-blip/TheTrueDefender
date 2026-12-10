<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Support\DateContext;
use App\Support\DraftCheck;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DateAccuracyTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_wrong_weekday_is_caught_and_right_one_passes(): void
    {
        $ref = Carbon::parse('2026-12-07 15:00', 'America/New_York');
        // Dec. 2, 2026 was a Wednesday (the Schumer post said Tuesday).
        $bad = DraftCheck::wrongWeekdays('<p>He won a leadership vote on Tuesday, December 2.</p>', $ref);
        $this->assertCount(1, $bad);
        $this->assertStringContainsString('Wednesday', $bad[0]);

        $this->assertSame([], DraftCheck::wrongWeekdays('<p>Waltz spoke Monday, December 7, and again on Wed., Dec. 2.</p>', $ref));
        $this->assertSame([], DraftCheck::wrongWeekdays('<p>The vote was Wednesday (Dec. 2).</p>', $ref));
        // Explicit year is respected; day-month order too.
        $this->assertCount(1, DraftCheck::wrongWeekdays('<p>On Friday, Dec. 2, 2025 the court ruled.</p>', $ref)); // Dec 2 2025 = Tuesday
        $this->assertCount(1, DraftCheck::wrongWeekdays('<p>It closed on Saturday, 6 December.</p>', $ref));
        // Without a year, the nearest year to the reference date is used (Jan. 3 here = 2027, a Sunday).
        $this->assertSame([], DraftCheck::wrongWeekdays('<p>Hearings resume Sunday, Jan. 3.</p>', $ref));
        // A weekday not tied to a date is not judged.
        $this->assertSame([], DraftCheck::wrongWeekdays('<p>On Tuesday, 2 people were hurt in December.</p>', $ref));
    }

    public function test_publish_gate_blocks_a_wrong_weekday(): void
    {
        $post = new Post(['title' => 'Senate leadership vote', 'body' => '<p>Schumer won the vote on Tuesday, December 2, aides said.</p>']);
        $post->published_at = Carbon::parse('2026-12-07 12:00', 'UTC');
        $this->assertArrayHasKey('wrong-weekday', PublishGate::originality($post));

        $post->body = '<p>Schumer won the vote on Wednesday, December 2, aides said.</p>';
        $this->assertArrayNotHasKey('wrong-weekday', PublishGate::originality($post));
    }

    public function test_date_context_states_today_and_a_calendar_in_new_york_time(): void
    {
        // 02:30 UTC on Dec. 8 is still Monday evening, Dec. 7, in New York.
        $block = DateContext::block(Carbon::parse('2026-12-08 02:30', 'UTC'));
        $this->assertStringContainsString('TODAY: Monday, December 7, 2026', $block);
        $this->assertStringContainsString('2026-12-02 = Wednesday, Dec. 2, 2026', $block);
        $this->assertStringContainsString('2026-12-06 = Sunday, Dec. 6, 2026  <- yesterday', $block);
    }

    public function test_newest_source_age(): void
    {
        $ref = Carbon::parse('2026-12-07 12:00', 'UTC');
        $this->assertNull(DraftCheck::newestSourceAgeDays([['text' => 'x']], $ref));
        $age = DraftCheck::newestSourceAgeDays([['published_at' => '2026-10-31T10:00:00Z'], ['published_at' => '2026-10-20']], $ref);
        $this->assertEqualsWithDelta(37.1, $age, 0.2);
        $this->assertLessThan(1, DraftCheck::newestSourceAgeDays([['published_at' => '2026-10-31'], ['modified_at' => '2026-12-07T06:00:00Z']], $ref));
    }

    public function test_editing_a_live_article_stamps_updated_but_publishing_does_not(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        $cat = \App\Models\Category::create(['name' => 'US News', 'slug' => 'us-news']);
        $post = Post::create(['title' => 'Miss Universe winner', 'slug' => 'miss-universe-' . uniqid(), 'category_id' => $cat->id,
            'status' => 'published', 'published_at' => now(), 'body' => '<p>First version.</p>',
            'push_notified_at' => now(), 'social_posted_at' => now()]);
        $this->assertNull($post->content_updated_at);

        Carbon::setTestNow('2026-12-09 13:35:00');
        $post->update(['views' => 5]);
        $this->assertNull($post->fresh()->content_updated_at);

        $post->update(['body' => '<p>Second version with a later report.</p>']);
        $this->assertSame('2026-12-09 13:35:00', $post->fresh()->content_updated_at->format('Y-m-d H:i:s'));
    }
}
