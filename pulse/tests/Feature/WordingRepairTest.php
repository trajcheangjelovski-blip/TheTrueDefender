<?php

namespace Tests\Feature;

use App\Support\WordingRepair;
use Tests\TestCase;

/** Publishing-rule problems fixed in code (8 Dec): only removing or completing text the article already has. */
class WordingRepairTest extends TestCase
{
    private function p(string ...$texts): string
    {
        return implode('', array_map(fn ($t) => "<p>{$t} The county confirmed the detail on Friday afternoon.</p>", $texts));
    }

    public function test_a_vague_report_attribution_keeps_the_named_source(): void
    {
        $this->assertSame('<p>The powers start Jan. 1, according to ARD and WDR.</p>',
            WordingRepair::namedReports('<p>The powers start Jan. 1, according to reports citing ARD and WDR.</p>'));
        $this->assertNull(WordingRepair::namedReports('<p>The powers start Jan. 1, according to reports.</p>'), 'no named source: left to the writer');
    }

    public function test_the_last_article_paragraph_is_dropped_but_notes_and_short_articles_stay(): void
    {
        $note = '<p class="correction-note"><em>Correction: an earlier version misstated a date.</em></p>';
        $out = WordingRepair::withoutLastParagraph($this->p('One.', 'Two.', 'Three.', 'Four ends here.') . $note);
        $this->assertStringNotContainsString('Four ends here', $out);
        $this->assertStringContainsString('Three.', $out);
        $this->assertStringContainsString('correction-note', $out, 'a correction note is never removed');

        $this->assertNull(WordingRepair::withoutLastParagraph($this->p('One.', 'Two.', 'Three.')), 'never cut an article to fewer than three paragraphs');

        $withHeading = $this->p('One.', 'Two.', 'Three.') . '<h2>What comes next</h2>' . $this->p('Four.');
        $this->assertStringNotContainsString('What comes next', WordingRepair::withoutLastParagraph($withHeading), 'no heading left heading nothing');
    }

    public function test_a_repair_is_kept_only_when_it_removes_a_problem_and_adds_none(): void
    {
        // Simulated rules: the last paragraph must not contain ECHO (repeats opening) or BACKGROUND.
        $wordingOf = function (array $d) {
            preg_match_all('#<p>(.*?)</p>#', $d['body'], $m);
            $last = end($m[1]);

            return array_filter([
                'ending-repeats-opening' => str_contains($last, 'ECHO') ? 'repeats' : null,
                'background-ending' => str_contains($last, 'BACKGROUND') ? 'background' : null,
            ]);
        };

        $fine = ['body' => $this->p('One.', 'Two.', 'Three.', 'ECHO.')];
        $this->assertStringNotContainsString('ECHO', WordingRepair::apply($fine, $wordingOf)['body']);

        $worse = ['body' => $this->p('One.', 'Two.', 'BACKGROUND.', 'ECHO.')];
        $this->assertNull(WordingRepair::apply($worse, $wordingOf), 'dropping it would end on background: kept for the writer');

        $short = ['body' => $this->p('One.', 'Two.', 'Three.', 'ECHO.')];
        $this->assertNull(WordingRepair::apply($short, $wordingOf, 1000 + str_word_count(strip_tags($short['body'])) - 5), 'under the length floor: not dropped');
    }
}
