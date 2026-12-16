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
