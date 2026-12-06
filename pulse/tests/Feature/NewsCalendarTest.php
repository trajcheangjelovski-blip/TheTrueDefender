<?php

namespace Tests\Feature;

use App\Services\SourcePacket;
use App\Support\NewsCalendar;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Weekdays are resolved to the right dates: "on Saturday" in a story published on a
 * Saturday is that day (a Dec. 5 execution was once dated Nov. 28 and dropped as old
 * news), and the AI prompts get a calendar so models look weekdays up.
 */
class NewsCalendarTest extends TestCase
{
    private function isoFor(string $text, string $published): array
    {
        return array_column(SourcePacket::datesMentioned($text, $published), 'iso');
    }

    public function test_on_a_weekday_in_a_story_published_that_weekday_is_the_same_day(): void
    {
        // Saturday, Dec. 5, 2026, 4:11 p.m. in New York.
        $iso = $this->isoFor('Hasan was executed by firing squad on Saturday.', '2026-12-05T21:11:09Z');

        $this->assertSame(['2026-12-05'], $iso);
    }

    public function test_last_weekday_is_strictly_before_publication(): void
    {
        $this->assertSame(['2026-11-28'], $this->isoFor('The appeal was filed last Saturday.', '2026-12-05T21:11:09Z'));
    }

    public function test_earlier_weekdays_still_resolve_back_into_the_same_week(): void
    {
        // Published Tuesday, Oct. 6: "on Saturday" is Oct. 3; "this past Wednesday" is Sept. 30.
        $this->assertSame(['2026-10-03'], $this->isoFor('It happened on Saturday.', '2026-10-06T14:00:00Z'));
        $this->assertSame(['2026-09-30'], $this->isoFor('Officials met this past Wednesday.', '2026-10-06T14:00:00Z'));
    }

    public function test_the_publication_day_is_taken_in_new_york_time(): void
    {
        // 9:30 p.m. Saturday in New York is 02:30 Sunday UTC: "on Saturday" is still that Saturday.
        $this->assertSame(['2026-12-05'], $this->isoFor('The vote was held on Saturday.', '2026-12-06T02:30:00Z'));
        $this->assertSame(['2026-12-04'], $this->isoFor('It was announced yesterday.', '2026-12-06T02:30:00Z'));
    }

    public function test_the_calendar_lists_the_last_seven_days_with_weekdays(): void
    {
        $block = NewsCalendar::block(Carbon::parse('2026-12-05 21:11:09', 'UTC'));

        $this->assertStringContainsString('Saturday = 2026-12-05 (today)', $block);
        $this->assertStringContainsString('Wednesday = 2026-12-02', $block);
        $this->assertStringContainsString('Sunday = 2026-11-29', $block);
        $this->assertStringNotContainsString('2026-11-28', $block);
        // A local model once called a real Dec. 2026 story "fictional" because its knowledge ended in 2024.
        $this->assertStringContainsString('Your own knowledge ends well before today', $block);
    }

    public function test_the_calendar_goes_into_the_research_writer_and_fact_check_prompts(): void
    {
        $root = dirname(__DIR__, 2) . '/app/Services/';
        foreach (['ResearchAnalyst.php', 'Rewriter.php', 'FactChecker.php'] as $file) {
            $this->assertStringContainsString('NewsCalendar::block(', file_get_contents($root . $file), $file);
        }
    }
}
