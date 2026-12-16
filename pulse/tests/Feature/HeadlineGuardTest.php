<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Services\AiClient;
use App\Services\HeadlineGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 8 Dec 2026, #172: the article said "performance improvement periods"; the headline, social post and search title
 * said "performance reviews". The texts readers see first are checked against the finished article before they go out.
 */
class HeadlineGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makePost(): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics']);
        $body = '<p>The Office of Personnel Management issued a final rule on Tuesday that generally limits performance improvement '
            . 'periods to 30 days for underperforming federal employees, Fox News Digital reported.</p>'
            . '<p>' . str_repeat('Employees who fail to demonstrate acceptable performance within that window will generally face removal proceedings. ', 8) . '</p>';

        return new Post(['title' => 'Trump admin limits federal performance reviews to 30 days in new rule', 'slug' => 'x', 'body' => $body,
            'excerpt' => 'The Office of Personnel Management issued a final rule limiting performance improvement periods to 30 days.',
            'social_text' => 'New rule cuts federal performance review time to 30 days', 'category_id' => $cat->id]);
    }

    private function ai(array $checks): AiClient
    {
        $ai = \Mockery::mock(AiClient::class)->makePartial();
        $ai->shouldReceive('json')->once()->andReturn(['checks' => $checks]);

        return $ai;
    }

    public function test_a_swapped_term_is_corrected_in_headline_and_social_post(): void
    {
        $post = $this->makePost();
        $changes = app(HeadlineGuard::class)->review($post, ['title', 'social_text'], $this->ai([
            ['field' => 'title', 'ok' => false, 'problem' => 'performance reviews is not performance improvement periods',
                'corrected' => 'Trump admin gives underperforming federal employees 30 days to improve under new rule'],
            ['field' => 'social_text', 'ok' => false, 'problem' => 'same term swap', 'corrected' => 'Underperforming federal employees now get 30 days to improve'],
        ]));

        $this->assertSame('Trump admin gives underperforming federal employees 30 days to improve under new rule', $post->title);
        $this->assertSame('Underperforming federal employees now get 30 days to improve', $post->social_text);
        $this->assertCount(2, $changes);
    }

    public function test_a_correction_that_brings_a_new_figure_or_name_is_not_used(): void
    {
        $post = $this->makePost();
        app(HeadlineGuard::class)->review($post, ['title', 'social_text'], $this->ai([
            ['field' => 'title', 'ok' => false, 'problem' => 'term swap', 'corrected' => 'Biden-era 90-day review rule scrapped by Kupor'],
            ['field' => 'social_text', 'ok' => false, 'problem' => 'term swap', 'corrected' => 'Rule affects 2 million workers'],
        ]));

        $this->assertSame('Trump admin limits federal performance reviews to 30 days in new rule', $post->title, 'left for an editor');
        $this->assertStringStartsWith('The Office of Personnel Management issued a final rule', $post->social_text, 'the checked summary instead');
    }

    public function test_an_echoed_reply_format_never_becomes_the_search_title(): void
    {
        $post = $this->makePost();
        $post->meta_title = 'Federal performance reviews capped at 30 days';
        app(HeadlineGuard::class)->review($post, ['meta_title'], $this->ai([
            ['field' => 'meta_title', 'ok' => false, 'problem' => 'term swap', 'corrected' => 'ok=true/false, problem: ..., corrected_version: ...'],
        ]));

        $this->assertStringNotContainsString('ok=', $post->meta_title);
        $this->assertStringStartsWith('Trump admin limits federal performance', $post->meta_title, 'falls back to the headline');
        $this->assertTrue(HeadlineGuard::placeholder('{corrected}'));
        $this->assertFalse(HeadlineGuard::placeholder('Underperforming federal employees now get 30 days to improve'));
        $this->assertFalse(HeadlineGuard::safe('Senate passes farm bill after midnight vote', 'The rule limits performance improvement periods.', 60), 'off-topic');
    }

    public function test_texts_that_are_fine_are_left_alone_and_a_failed_call_changes_nothing(): void
    {
        $post = $this->makePost();
        $this->assertSame([], app(HeadlineGuard::class)->review($post, ['title'], $this->ai([['field' => 'title', 'ok' => true, 'problem' => '', 'corrected' => '']])));

        $ai = \Mockery::mock(AiClient::class)->makePartial();
        $ai->shouldReceive('json')->once()->andReturn(null);
        $this->assertSame([], app(HeadlineGuard::class)->review($post, ['title', 'social_text'], $ai));
        $this->assertSame('New rule cuts federal performance review time to 30 days', $post->social_text);
    }

    public function test_every_prompt_that_writes_these_texts_carries_the_rule(): void
    {
        foreach (['app/Services/Rewriter.php', 'app/Services/SocialCaptionService.php'] as $f) {
            $this->assertStringContainsString('HeadlineGuard::TERM_RULE', file_get_contents(base_path($f)), $f);
        }
        $this->assertStringContainsString('performance improvement', file_get_contents(base_path('app/Services/SeoBooster.php')));
        $this->assertStringContainsString('performance improvement', file_get_contents(base_path('app/Services/FactChecker.php')));
        $this->assertStringContainsString('performance improvement period', file_get_contents(resource_path('editorial/policy.md')));
    }
}
