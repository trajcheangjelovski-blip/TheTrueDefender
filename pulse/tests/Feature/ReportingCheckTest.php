<?php

namespace Tests\Feature;

use App\Services\EditorialPipeline;
use App\Support\ReportingCheck;
use Tests\TestCase;

/**
 * 7 Dec 2026 review of #92 "Texas A&M Military Leader Retires After Failing to Report Assault Claim":
 * - the Post wrote that the cadet spoke to it "on Sunday"; our article said the report was "published Sunday"
 *   (it was published Monday, Dec. 7);
 * - the Post: "knowingly failing to report … is a criminal offense and grounds for mandatory termination", and the
 *   university found the failure "unknowing"; our lede called that "a finding that contradicts state law requiring
 *   mandatory termination" and the excerpt said "despite state law mandating termination";
 * - an incident from January 2024 reported in December 2026 must be dated in the opening.
 * These tests pin the deterministic checks (App\Support\ReportingCheck) for every future article.
 */
class ReportingCheckTest extends TestCase
{
    /** Paraphrased fixture in the shape of the source report. */
    private function sources(): array
    {
        return [[
            'published_at' => '2026-12-07T12:30:00+00:00',
            'text' => 'Lt. Col. Jeffery D. Gardner was allowed to quietly step away last month even after the university determined he failed to report the alleged January 2024 crime. '
                . '"I trusted him," the cadet told The Post on Sunday. '
                . 'Under Texas law, knowingly failing to report suspected sexual misconduct when required to do so is a criminal offense and grounds for mandatory termination. '
                . 'But the university ruled in June 2025 that he failed to do so "unknowingly." '
                . 'Texas A&M did not respond to Post requests for comment. Two men entered the country illegally, officials said.',
        ]];
    }

    private function critical(array $findings, string $needle): array
    {
        return array_values(array_filter($findings, fn ($f) => $f['severity'] === 'critical' && str_contains($f['problem'] . ' ' . $f['claim'], $needle)));
    }

    private function body(string $extra = ''): string
    {
        return '<p>Lt. Col. Jeffery D. Gardner, who oversaw discipline in the Corps of Cadets, retired last month after Texas A&M found he failed to report a cadet\'s January 2024 sexual assault allegation, the New York Post reported Dec. 7.</p>'
            . '<p>The university ruled in June 2025 that the failure was "unknowingly" committed.</p>' . $extra;
    }

    public function test_a_weekday_moved_from_the_interview_to_the_publication_is_critical(): void
    {
        $f = ReportingCheck::findings('T', $this->body('<p>According to a New York Post report published Sunday, the cadet went to police months later.</p>'), $this->sources());
        $hit = $this->critical($f, 'published "Sunday"');
        $this->assertCount(1, $hit);
        $this->assertStringContainsString('Monday', $hit[0]['problem']);
        $this->assertStringContainsString('told The Post on Sunday', $hit[0]['problem']);
    }

    public function test_the_weekday_kept_with_its_own_event_passes(): void
    {
        $f = ReportingCheck::findings('T', $this->body('<p>The cadet told the Post on Sunday that she trusted him.</p>'), $this->sources());
        $this->assertSame([], $f);
    }

    public function test_a_weekday_no_source_gives_is_critical(): void
    {
        $f = ReportingCheck::findings('T', $this->body('<p>Gardner left his office on Friday.</p>'), $this->sources());
        $this->assertCount(1, $this->critical($f, 'no source names that weekday'));
    }

    public function test_a_weekday_that_does_not_match_its_date_is_critical(): void
    {
        $f = ReportingCheck::findings('T', $this->body('<p>The cadet spoke to the Post on Sunday, Dec. 7.</p>'), $this->sources());
        $hit = $this->critical($f, 'was a Monday');
        $this->assertCount(1, $hit);
        // Named days are not weekday references.
        $this->assertSame([], ReportingCheck::findings('T', $this->body('<p>Stores opened early for Black Friday.</p>'), $this->sources()));
    }

    public function test_a_legal_conclusion_in_our_own_voice_is_critical_in_body_and_excerpt(): void
    {
        $body = $this->body('<p>The university determined that Gardner failed to report the disclosure, a finding that contradicts state law requiring mandatory termination for such failures.</p>');
        $excerpt = 'Gardner was allowed to retire after the university found he failed to report an assault allegation, despite state law mandating termination for such failures.';
        $f = ReportingCheck::findings('T', $body, $this->sources(), $excerpt);
        $this->assertCount(1, $this->critical($f, 'The article says "contradicts state law'));
        $excerptHit = $this->critical($f, 'The excerpt says "despite state law');
        $this->assertCount(1, $excerptHit);
        $this->assertSame($excerpt, $excerptHit[0]['claim']);
    }

    public function test_a_legal_rule_without_its_condition_is_critical(): void
    {
        $f = ReportingCheck::findings('T', $this->body('<p>Under Texas law, failing to report suspected sexual misconduct is grounds for mandatory termination.</p>'), $this->sources());
        $hit = $this->critical($f, 'without the condition');
        $this->assertCount(1, $hit);
        $this->assertStringContainsString('knowingly', $hit[0]['problem']);
    }

    public function test_the_law_stated_with_its_condition_and_attributed_claims_pass(): void
    {
        $ok = '<p>Under Texas law, knowingly failing to report suspected sexual misconduct is a criminal offense and grounds for mandatory termination.</p>'
            . '<p>A knowing failure would have required termination; the university called his failure unknowing.</p>'
            . '<p>A lawsuit alleges the university violated federal law.</p>'
            . '<p>Two men entered the country illegally.</p>';
        $this->assertSame([], ReportingCheck::findings('T', $this->body($ok), $this->sources()));
    }

    public function test_an_old_event_must_be_dated_in_the_opening(): void
    {
        $research = ['event' => ['event_date' => '2024-01-01']];
        $undated = '<p>A Texas A&M official who failed to report a cadet\'s sexual assault allegation has retired.</p><p>The university ruled that the failure was unknowing.</p>';
        $f = ReportingCheck::findings('T', $undated, $this->sources(), '', $research);
        $hit = $this->critical($f, 'dates from January 2024');
        $this->assertCount(1, $hit);
        $this->assertStringContainsString('in January 2024', $hit[0]['fix']);

        // Dated in the opening: fine.
        $this->assertSame([], ReportingCheck::findings('T', $this->body(), $this->sources(), '', $research));
        // A research date no source gives (#92 had "2025-12-31" from "last month") is not used to judge the opening.
        $this->assertSame([], ReportingCheck::findings('T', $undated, $this->sources(), '', ['event' => ['event_date' => '2025-12-31']]));
        // A recent event needs no date in the opening.
        $this->assertSame([], ReportingCheck::findings('T', $undated, $this->sources(), '', ['event' => ['event_date' => '2026-12-05']]));
    }

    public function test_meta_text_may_not_draw_a_legal_conclusion_the_article_does_not(): void
    {
        $article = $this->body('<p>Under Texas law, knowingly failing to report is a criminal offense and grounds for mandatory termination.</p>');
        $bad = 'Gardner retired after failing to report an assault claim, contradicting state law requiring mandatory termination.';
        $this->assertNotSame([], ReportingCheck::metaProblems($bad, $article));
        $this->assertNotSame([], ReportingCheck::metaProblems('State law requires termination for failing to report, yet Gardner retired.', $article));
        $this->assertSame([], ReportingCheck::metaProblems('Texas A&M official retires after university finds he unknowingly failed to report an assault claim.', $article));

        $draft = ['headline' => 'Texas A&M official retires', 'excerpt' => 'He retired.', 'body' => $article];
        $this->assertSame('fallback', EditorialPipeline::safeMeta($bad, $draft, 'fallback'));
        $this->assertSame('Texas A&M official retires', EditorialPipeline::safeMeta('Texas A&M official retires', $draft, 'fallback'));
    }

    public function test_sentences_do_not_break_after_abbreviations(): void
    {
        $this->assertSame(
            ['Lt. Col. Jeffery D. Gardner retired on Dec. 7 in the U.S. Army town.', 'He left.'],
            ReportingCheck::sentences('Lt. Col. Jeffery D. Gardner retired on Dec. 7 in the U.S. Army town. He left.')
        );
    }
}
