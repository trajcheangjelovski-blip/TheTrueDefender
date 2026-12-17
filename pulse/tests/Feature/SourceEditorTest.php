<?php

namespace Tests\Feature;

use App\Services\SourceEditor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

/** The OpenAI editor's correction rules (SourceEditor::apply / styleProblem / validReply). The review flow: OpenAiEditorTest. */
class SourceEditorTest extends TestCase
{
    public function test_an_unsourced_replacement_is_dropped_and_the_proven_one_still_applies(): void
    {
        $result = SourceEditor::apply(['body' => '<p>Curry had an irregular heartbeat on Friday.</p>'], [
            ['field' => 'body', 'original' => 'an irregular heartbeat', 'replacement' => 'cardiomyopathy', 'source_index' => 0, 'quote' => 'confirmed diagnosis'],
            ['field' => 'body', 'original' => 'Friday', 'replacement' => 'Thursday', 'source_index' => 0, 'quote' => 'tests on Thursday'],
        ], [['text' => 'An irregular heartbeat prompted further tests on Thursday.']], $dropped);
        $this->assertSame('<p>Curry had an irregular heartbeat on Thursday.</p>', $result['body']);
        $this->assertSame([0 => 'no matching evidence passage'], $dropped);
    }

    public function test_a_quote_matches_across_typographic_quotes_and_spacing(): void
    {
        $result = SourceEditor::apply(['body' => '<p>He said it was over.</p>'], [
            ['type' => 'fact', 'field' => 'body', 'original' => 'it was over', 'replacement' => 'it was "not over"', 'source_index' => 0, 'quote' => 'He said it was "not   over"'],
        ], [['text' => 'He said it was “not over” on Monday.']], $dropped);
        $this->assertSame([], $dropped);
        $this->assertSame('<p>He said it was &quot;not over&quot;.</p>', $result['body']);
    }

    public function test_a_deletion_can_remove_a_repeated_lead_without_touching_links(): void
    {
        $body = '<p>Repeated lead.</p><p>Read the <a href="/report">report</a>.</p>';
        $result = SourceEditor::apply(['body' => $body], [
            ['field' => 'body', 'original' => 'Repeated lead.', 'replacement' => '', 'source_index' => -1, 'quote' => ''],
        ], []);
        $this->assertSame('<p>Read the <a href="/report">report</a>.</p>', $result['body']);
    }

    public function test_a_citation_url_cannot_be_rewritten_by_an_edit(): void
    {
        $body = '<p><a href="/url">report</a></p>';
        $result = SourceEditor::apply(['body' => $body], [
            ['field' => 'body', 'original' => '/url', 'replacement' => '', 'source_index' => -1, 'quote' => ''],
        ], [], $dropped);
        $this->assertSame($body, $result['body']);
        $this->assertSame([0 => 'crossed markup'], $dropped);
    }

    // 16 Dec 2026, #804: corrections quoting a sentence with a link in it were rejected, twice.
    private const LINKED = '<p>Ms. James&#039; office subpoenaed Nvidia last month, according to <a href="https://nypost.com/x">the New York Post</a>.</p><p>Next paragraph.</p>';

    public function test_a_correction_across_a_link_applies_and_keeps_the_link(): void
    {
        $result = SourceEditor::apply(['body' => self::LINKED], [
            ['type' => 'fact', 'field' => 'body', 'original' => "Ms. James' office subpoenaed Nvidia last month, according to the New York Post.",
                'replacement' => "Ms. James' office subpoenaed Nvidia in November, according to the New York Post.", 'source_index' => 0, 'quote' => 'subpoenaed Nvidia in November'],
        ], [['text' => 'The attorney general subpoenaed Nvidia in November.']], $dropped);
        $this->assertSame([], $dropped);
        $this->assertSame('<p>Ms. James&#039; office subpoenaed Nvidia in November, according to <a href="https://nypost.com/x">the New York Post</a>.</p><p>Next paragraph.</p>', $result['body']);
    }

    public function test_a_fact_correction_of_the_linked_outlet_drops_that_link(): void
    {
        $result = SourceEditor::apply(['body' => self::LINKED], [
            ['type' => 'fact', 'field' => 'body', 'original' => 'according to the New York Post', 'replacement' => 'the Wall Street Journal reported', 'source_index' => 0, 'quote' => 'the Wall Street Journal reported'],
        ], [['text' => 'The subpoena came last month, the Wall Street Journal reported.']], $dropped);
        $this->assertSame([], $dropped);
        $this->assertStringContainsString('last month, the Wall Street Journal reported.</p>', $result['body']);
        $this->assertStringNotContainsString('nypost.com', $result['body']);
    }

    public function test_a_style_edit_may_not_remove_a_link_or_cross_a_paragraph(): void
    {
        $result = SourceEditor::apply(['body' => self::LINKED], [
            ['type' => 'style', 'field' => 'body', 'original' => 'according to the New York Post', 'replacement' => 'reports said'],
            ['type' => 'style', 'field' => 'body', 'original' => 'the New York Post. Next paragraph.', 'replacement' => 'the New York Post. Next.'],
        ], [], $dropped);
        $this->assertSame(self::LINKED, $result['body']);
        $this->assertSame([0 => 'a style edit may not remove a link', 1 => 'did not uniquely match the draft'], $dropped);
    }

    // 17 Dec 2026, #855: four "supported as written" fact edits (replacement = original) and a rewrite that kept the
    // sentence's own link were counted as failed corrections and sent the story to a $0.05 second opinion.
    public function test_an_edit_that_changes_nothing_is_skipped_not_dropped(): void
    {
        $body = '<p>Lutnick called the claims “completely false.”</p>';
        $result = SourceEditor::apply(['body' => $body], [
            ['type' => 'fact', 'field' => 'body', 'original' => 'Lutnick called the claims "completely false."', 'replacement' => 'Lutnick called the claims "completely false."',
                'source_index' => 0, 'quote' => 'Supported as written'],
        ], [['text' => 'Unrelated text.']], $dropped);
        $this->assertSame([], $dropped);
        $this->assertSame($body, $result['body']);
    }

    public function test_a_rewrite_quoting_html_that_keeps_its_own_link_applies(): void
    {
        $old = 'officials sounded alarms six months ago, a cable reviewed by <a href="https://www.cbsnews.com/x" target="_blank">CBS News</a> shows';
        $result = SourceEditor::apply(['body' => "<p>State Department {$old}.</p>"], [
            ['type' => 'fact', 'field' => 'body', 'original' => $old, 'replacement' => 'officials warned in June, a cable reviewed by <a href="https://www.cbsnews.com/x" target="_blank">CBS News</a> shows',
                'source_index' => 0, 'quote' => 'officials warned in June'],
        ], [['text' => 'State Department officials warned in June about smuggling.']], $dropped);
        $this->assertSame([], $dropped);
        $this->assertSame('<p>State Department officials warned in June, a cable reviewed by <a href="https://www.cbsnews.com/x" target="_blank">CBS News</a> shows.</p>', $result['body']);

        SourceEditor::apply(['body' => "<p>State Department {$old}.</p>"], [
            ['type' => 'fact', 'field' => 'body', 'original' => $old, 'replacement' => 'officials warned, per <a href="https://evil.example/">this</a>',
                'source_index' => 0, 'quote' => 'officials warned in June'],
        ], [['text' => 'State Department officials warned in June about smuggling.']], $dropped);
        $this->assertSame([0 => 'a correction may not add a link'], $dropped);
    }

    public function test_859_visible_original_can_retain_links_from_the_actual_paragraph(): void
    {
        $link = '<a href="https://laist.com/report">LAist</a>';
        $quote = 'Two employees expect no track this year';
        $result = SourceEditor::apply(['body' => "<p>The agency confirmed it, per {$link}.</p>"], [
            ['type' => 'fact', 'field' => 'body', 'original' => '<p>The agency confirmed it, per LAist.</p>',
                'replacement' => "<p>{$quote}, per {$link}.</p>", 'source_index' => 0, 'quote' => $quote],
        ], [['text' => $quote]], $dropped);
        $this->assertSame([], $dropped);
        $this->assertSame("<p>{$quote}, per {$link}.</p>", $result['body']);
    }

    public function test_locate_finds_curly_quotes_and_rejects_half_a_link(): void
    {
        $this->assertNotNull(SourceEditor::locate('<p>It’s “done,” he said.</p>', 'It\'s "done," he said.'));
        $this->assertNull(SourceEditor::locate(self::LINKED, 'according to the New'));   // would cut the link open
    }

    public function test_overlapping_corrections_are_rejected_together(): void
    {
        $this->expectException(UnexpectedValueException::class);
        SourceEditor::apply(['body' => '<p>The party won 47 seats.</p>'], [
            ['field' => 'body', 'original' => 'won 47', 'replacement' => 'won 21', 'source_index' => 0, 'quote' => 'The party won 21'],
            ['field' => 'body', 'original' => '47 seats', 'replacement' => '21 seats', 'source_index' => 0, 'quote' => 'won 21 seats.'],
        ], [['text' => 'The party won 21 seats.']]);
    }

    public function test_an_ambiguous_original_is_dropped(): void
    {
        SourceEditor::apply(['body' => '<p>On Monday police said. On Monday officials said.</p>'], [
            ['field' => 'body', 'original' => 'On Monday', 'replacement' => 'On Tuesday', 'source_index' => 0, 'quote' => 'arrested on Tuesday'],
        ], [['text' => 'He was arrested on Tuesday.']], $dropped);
        $this->assertSame([0 => 'did not uniquely match the draft'], $dropped);
    }

    public static function styleCases(): array
    {
        return [
            'plain rewording' => ['officials said the plan was good', 'officials praised the plan', null],
            'new number' => ['the plan', 'the $40 plan', 'a style edit added a number (40)'],
            'new name' => ['the governor said', 'Governor Hochul said', 'a style edit added a name or term (Hochul)'],
            'new quotation' => ['he criticized it', 'he called it "a disaster for everyone"', 'a style edit added a quotation'],
            'known name' => ['the senator said', 'Smith said', null],
        ];
    }

    #[DataProvider('styleCases')]
    public function test_style_edits_add_no_facts(string $old, string $new, ?string $problem): void
    {
        $this->assertSame($problem, SourceEditor::styleProblem($old, $new, 'senator john smith said the plan was good'));
    }

    public function test_replies_must_have_the_expected_shape(): void
    {
        $ok = ['decision' => 'approved', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [], 'edits' => []];
        $this->assertSame($ok, SourceEditor::validReply($ok));
        $this->assertNull(SourceEditor::validReply(['decision' => 'hold'] + $ok));            // a hold needs its reason
        $this->assertNull(SourceEditor::validReply(['decision' => 'needs_research'] + $ok, true));   // no third round
        $this->assertNull(SourceEditor::validReply(['decision' => 'publish'] + $ok));
        $this->assertNull(SourceEditor::validReply('text'));
    }
}
