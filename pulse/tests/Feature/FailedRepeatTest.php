<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\Deduplicator;
use App\Services\FactChecker;
use App\Support\SameEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec 2026, an hour with no news post: false "critical" findings whose own explanation said the article matched
 * a source ("Source 2 states Ocasio-Cortez is 37. The article repeats this."), and new stories about events that
 * had just failed the fact-check (#158 -> #165, #163 -> #164) took full AI runs again.
 */
class FailedRepeatTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_critical_that_says_the_article_matches_a_source_is_recognised(): void
    {
        foreach ([
            'Critical fact check: Source 2 states Ocasio-Cortez is 37. The article repeats this. However, Source 1 does not confirm it.',
            'Critical age error: she was born in 1990. The article and Source 2 state \'37\'.',
            'The article correctly identifies the day as Sunday, but the calendar shows today is Tuesday.',
            "The article attributes the Truth Social post to 'Monday' (Dec 7), which matches the source.",
            'The article omits this sentence. This is not an error, just omission.',
        ] as $problem) {
            $this->assertTrue(FactChecker::agreesWithSource($problem), $problem);
        }
        foreach ([
            'The sources say 43 people died; the article says 34.',
            'The article incorrectly places the interview on Tuesday; the sources say Sunday.',
            'This quotation joins separate remarks into one quotation.',
            'No source says the suspect was charged; the article states it as fact.',
        ] as $problem) {
            $this->assertFalse(FactChecker::agreesWithSource($problem), $problem);
        }
    }

    // 16 Dec 2026, #805: a "critical" headline finding whose fix was the same headline held a correct story twice.
    public function test_a_fix_that_changes_nothing_is_recognised(): void
    {
        $title = "Army soldier testifies he didn't believe Maduro bets were illegal";
        $this->assertTrue(FactChecker::noOpFix(['claim' => "The headline '{$title}' presents the defense's argument as fact",
            'fix' => "Change headline to: 'Army soldier testifies he did not believe Maduro bets were illegal'."], $title));
        $this->assertTrue(FactChecker::noOpFix(['claim' => 'x', 'fix' => 'None.'], $title));
        $this->assertTrue(FactChecker::noOpFix(['claim' => 'x', 'fix' => 'No change needed'], $title));
        $this->assertTrue(FactChecker::noOpFix(['claim' => "The article says 'police confirmed two deaths on Tuesday'",
            'fix' => 'Keep: "Police confirmed two deaths on Tuesday."'], ''));

        // Real fixes: a different wording, an attribution added, or no quoted text at all.
        $this->assertFalse(FactChecker::noOpFix(['claim' => "The headline '{$title}'",
            'fix' => "Change headline to: 'Army soldier testifies he didn't believe Maduro bets were illegal, as prosecutors allege otherwise'"], $title));
        $this->assertFalse(FactChecker::noOpFix(['claim' => 'x', 'fix' => "Change headline to: 'Soldier says he did not think Maduro bets broke the law'"], $title));
        $this->assertFalse(FactChecker::noOpFix(['claim' => 'x', 'fix' => 'Attribute the claim to the New York Post.'], $title));
        $this->assertFalse(FactChecker::noOpFix(['claim' => 'x', 'fix' => ''], $title));
        $this->assertTrue(FactChecker::saysNoProblem('No issue found here.'));
    }

    private function story(string $review, int $hoursAgo = 1, string $title = 'AOC to run for Senate'): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics']);
        $event = ['title' => $title, 'what_happened' => 'Ocasio-Cortez announced a Senate run.', 'where' => 'New York', 'event_type' => 'Announcement', 'event_date' => '2026-12-08'];
        $pkg = ['event' => $event, 'event_key' => \App\Services\ResearchAnalyst::eventKey($event), 'latest_development' => ['date' => '2026-12-08', 'summary' => 'She announced it.']];
        $post = Post::create(['title' => $title . ' ' . uniqid(), 'slug' => 'p-' . uniqid(), 'body' => '<p>x</p>', 'category_id' => $cat->id,
            'status' => 'draft', 'queued_at' => now(), 'source_url' => 'https://example.com/a', 'push_notified_at' => now(), 'social_posted_at' => now()]);
        $post->forceFill(['review_status' => $review, 'research_package' => $pkg, 'event_key' => $pkg['event_key'], 'event_date' => '2026-12-08',
            'fact_check' => $review === '' ? null : ['verdict' => $review], 'created_at' => now()->subHours($hoursAgo)])->save();

        return $post;
    }

    public function test_a_new_story_about_an_event_that_just_failed_is_not_run_again(): void
    {
        app()->instance(Deduplicator::class, new class extends Deduplicator
        {
            public function __construct() {}

            public function embed(string $text): ?array
            {
                return null;
            }
        });
        SameEvent::flush();
        $failed = $this->story('needs_research', 2);
        $new = $this->story('', 0);
        $hit = SameEvent::alreadyFailed($new, (array) $new->research_package);
        $this->assertSame($failed->id, $hit['post']->id ?? null);
        $this->assertStringContainsString('failed the fact-check', $hit['reason']);

        // The earlier story itself keeps its own retries.
        $this->assertNull(SameEvent::alreadyFailed($failed, (array) $failed->research_package));
    }

    public function test_an_old_failure_or_a_story_still_in_progress_does_not_block(): void
    {
        SameEvent::flush();
        $this->story('needs_research', 30);   // more than a day ago
        $this->story('', 1);                  // not fact-checked yet
        $new = $this->story('', 0);
        $this->assertNull(SameEvent::alreadyFailed($new, (array) $new->research_package));
    }
}
