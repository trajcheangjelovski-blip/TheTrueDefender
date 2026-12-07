<?php

namespace Tests\Feature;

use App\Support\FlaggedClaimRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 7 Dec review of #63 and #29: the automatic claim remover left "He won a seat in the U.S." (it split after
 * "U.S."), a Van Hollen quote without its closing half, and "She noted…" after the sentence that introduced her.
 */
class ClaimRemoverSafetyTest extends TestCase
{
    use RefreshDatabase;

    /** The article's own text as its source, so only the remover's safety rules can refuse a removal. */
    private function sources(string $body): array
    {
        return [['name' => 'Example', 'url' => 'https://example.com/a', 'text' => html_entity_decode(strip_tags(str_replace('</p>', ' ', $body)))]];
    }

    private function fc(string $claim): array
    {
        return ['verdict' => 'needs_rewrite', 'claims_checked' => 5, 'critical' => 1, 'unverified' => [],
            'issues' => [['claim' => $claim, 'problem' => 'No source states this.', 'severity' => 'critical', 'fix' => 'Remove it.']],
            'source_conflicts' => [], 'source_support' => [], 'sensitive' => false, 'summary' => ''];
    }

    private function draft(string $body): array
    {
        return ['headline' => 'H', 'excerpt' => 'E', 'body' => $body, 'story_type' => 'politics', 'meta_title' => 'M',
            'meta_description' => 'D', 'takeaways' => [], 'corrections' => [], 'change_summary' => ''];
    }

    public function test_a_sentence_is_not_cut_after_an_abbreviation(): void
    {
        $body = '<p>Schumer was elected to the Assembly in 1974. He won a seat in the U.S. House in 1980 at age 29, representing a Brooklyn district for nine terms.</p>'
            . '<p>Schumer has led Senate Democrats since 2017 and remains majority leader.</p>';
        $out = FlaggedClaimRemover::apply($this->draft($body), $this->fc('House in 1980 at age 29, representing a Brooklyn district for nine terms'), $this->sources($body), null);

        $this->assertNotNull($out);
        $this->assertStringNotContainsString('He won a seat in the U.S.', $out[0]['body'], 'the whole sentence goes, not half of it');
        $this->assertStringContainsString('elected to the Assembly in 1974.', $out[0]['body']);
    }

    public function test_a_quotation_is_not_left_open(): void
    {
        $body = '<p>Van Hollen issued a statement after the vote. "I am ready to work alongside Senator Schumer to respond to that call. Our work has just begun," Van Hollen said.</p>'
            . '<p>Schumer has led Senate Democrats since 2017.</p>';
        // The finding names only the quotation's second sentence (#63).
        $out = FlaggedClaimRemover::apply($this->draft($body), $this->fc('Our work has just begun'), $this->sources($body), null);

        $this->assertNotNull($out);
        $this->assertSame(0, substr_count(strip_tags($out[0]['body']), '"') % 2, 'no quotation is left without its closing half');
        $this->assertStringNotContainsString('I am ready', $out[0]['body'], 'the quotation goes as one unit');
        $this->assertStringContainsString('Van Hollen issued a statement after the vote.', $out[0]['body']);
    }

    public function test_a_removal_that_orphans_a_pronoun_is_refused(): void
    {
        $body = '<p>Sarah Adams, a former CIA officer, opposed any U.S. military assistance to Syria on Wednesday.</p>'
            . '<p>She noted the history of Ahmed al-Sharaa, who led the Nusra Front.</p>'
            . '<p>Officials said the program could start in March.</p>';
        $out = FlaggedClaimRemover::apply($this->draft($body), $this->fc('Sarah Adams, a former CIA officer, opposed any U.S. military assistance to Syria'), $this->sources($body), null);

        $this->assertNull($out, '"She noted…" would be left without her');

        // Control: the same removal is made when no pronoun depends on it.
        $plain = str_replace('She noted', 'Analysts noted', $body);
        $this->assertNotNull(FlaggedClaimRemover::apply($this->draft($plain), $this->fc('Sarah Adams, a former CIA officer, opposed any U.S. military assistance to Syria'), $this->sources($plain), null));
    }
}
