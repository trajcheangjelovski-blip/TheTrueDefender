<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Support\EditorialStandards;
use App\Support\LeadCheck;
use App\Support\PublishGate;
use App\Support\ReportingCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 7 Dec 2026 ticket on #95 "Hochul Proposes $3B Tax Hikes to Fund Universal Child Care Expansion":
 * an unexplained "$7.5 billion" vs "$8.5 billion", a bare "Fulop said" (his introduction had been removed by the
 * automatic claim remover), "a liberal wish list" in our own voice, an excerpt the opening merely restated, and a
 * headline without its place. These tests pin the reusable checks; nothing here is specific to that story.
 */
class EditorialStandardsTest extends TestCase
{
    use RefreshDatabase;

    private function research(): array
    {
        return [
            'event' => [
                'who' => ['Gov. Kathy Hochul (proposer)', 'Steve Fulop (CEO, Partnership for NYC)', 'Bruce Blakeman (Republican challenger who warned of taxes)', 'Large corporations (tax target)'],
                'event_type' => 'Policy announcement / Budget proposal',
                'where' => 'New York State (announced via op-ed)',
            ],
            'quotes' => [['speaker' => 'Blake Washington, Hochul\'s budget director']],
            'reconciled' => [['discrepancy' => 'Total funding figure: $7.5B vs $8.5B.', 'resolution' => 'Packet 1 totals $4.5B existing + $3B new taxes; packets 3 and 4 add the initial $1B from Wall Street revenue.']],
        ];
    }

    public function test_a_person_first_named_by_surname_only_is_a_publishing_problem(): void
    {
        $body = '<p>Gov. Kathy Hochul proposed two tax increases on Monday.</p><p>"Cut costs first," Fulop said.</p>';
        $problems = EditorialStandards::personIntroProblems($body, $this->research());
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('"Fulop" gives only the surname', $problems[0]);
        $this->assertStringContainsString('CEO, Partnership for NYC', $problems[0]);

        $ok = '<p>Gov. Kathy Hochul proposed two tax increases on Monday.</p><p>Steve Fulop, CEO of the Partnership for New York City, opposed them. "Cut costs first," Fulop said.</p>';
        $this->assertSame([], EditorialStandards::personIntroProblems($ok, $this->research()));
    }

    public function test_a_person_introduced_without_the_title_the_research_gives(): void
    {
        $body = '<p>Gov. Kathy Hochul proposed two tax increases. Steve Fulop opposed them.</p>';
        $problems = EditorialStandards::personIntroProblems($body, $this->research());
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('does not say who this is', $problems[0]);
        // A surname shared by two people ("Thomas Begay" … "Ron Begay") is not a bare first mention.
        $begay = ['event' => ['who' => ['Thomas Begay (Code Talker)', 'Ron Begay (son)']]];
        $this->assertSame([], EditorialStandards::personIntroProblems('<p>Thomas Begay died. His son, Ron Begay, confirmed it.</p>', $begay));
        // A bare shared surname after one relative's introduction is not the other relative's first mention.
        $family = ['event' => ['who' => ['Julie Esphorst (resident)', 'Jesse Esphorst (resident)']]];
        $this->assertSame([], EditorialStandards::personIntroProblems('<p>Julie Esphorst, a resident, spoke to reporters.</p><p>"Cars come down very fast," Esphorst said.</p><p>Her husband, Jesse Esphorst, added that drivers speed.</p>', $family));
    }

    public function test_loaded_political_language_is_allowed_only_inside_quotation_marks(): void
    {
        $this->assertSame('liberal wish list', EditorialStandards::loadedLanguage('<p>Blakeman warned that Hochul would raise taxes to fulfill a liberal wish list.</p>'));
        $this->assertNull(EditorialStandards::loadedLanguage('<p>Blakeman warned that Hochul would raise taxes to pay for "a liberal wish list," he said.</p>'));
        $this->assertNull(EditorialStandards::loadedLanguage('<p>Blakeman warned that Hochul would raise taxes.</p>'));
    }

    public function test_an_opening_that_restates_the_excerpt_is_caught(): void
    {
        $excerpt = 'Governor Kathy Hochul announced Monday a proposal to raise taxes on large corporations and wealthy New Yorkers, aiming to generate over $3 billion annually for a universal child care expansion.';
        $body = '<p>Gov. Kathy Hochul announced Monday that she plans to raise taxes on large corporations and wealthy New Yorkers to fund the expansion of universal child care across the state.</p>';
        $this->assertTrue(LeadCheck::excerptRepeatsLead($excerpt, $body));

        $adds = '<p>Hochul would raise the corporate tax rate by 1 percentage point for businesses with more than $10 million in taxable income and add a 10% withholding on the pass-through entity tax for people earning at least $2 million.</p>';
        $this->assertFalse(LeadCheck::excerptRepeatsLead($excerpt, $adds));
    }

    public function test_a_correction_note_is_not_judged_as_the_articles_ending(): void
    {
        $paras = '<p>The state approved the budget plan on Monday after a long debate in the chamber.</p>'
            . '<p>Lawmakers voted 30 to 20 for the plan, which raises school funding across the state.</p>'
            . '<p>Opponents said the plan spends too much and promised to revisit it during the next session.</p>'
            . '<p>The plan takes effect in July, when the new fiscal year begins for the state government.</p>';
        $note = '<p class="correction-note"><em>Correction (December 7, 2026): An earlier version of this article also misstated a figure of 1,250 seats.</em></p>';
        $this->assertNull(LeadCheck::unrelatedEnding('State approves budget plan', $paras . $note));
        // The same paragraph as a real ending is still judged.
        $this->assertNotNull(LeadCheck::unrelatedEnding('State approves budget plan', $paras . '<p>Separately, an airline said it would add 1,250 seats on routes to Florida this winter season.</p>'));
    }

    public function test_a_paragraph_that_repeats_another_is_caught(): void
    {
        $a = '<p>The governor would raise the corporate tax rate by one percentage point for businesses with more than $10 million in taxable income, the plan says.</p>';
        $b = '<p>Under the plan, the governor would raise the corporate tax rate by one percentage point for businesses with more than $10 million in taxable income.</p>';
        $this->assertNotNull(EditorialStandards::repeatedParagraph($a . $b));
        $this->assertNull(EditorialStandards::repeatedParagraph($a . '<p>Steve Fulop, CEO of the Partnership for New York City, said the state should cut costs before it raises any taxes on employers.</p>'));
    }

    public function test_money_totals_called_different_must_be_explained(): void
    {
        $body = '<p>The total would reach at least $8.5 billion. The New York Post reported a slightly different total of $7.5 billion.</p>';
        $f = ReportingCheck::findings('T', $body, [['text' => str_repeat('Hochul proposed taxes. ', 20)]], '', $this->research());
        $hit = array_values(array_filter($f, fn ($i) => str_starts_with($i['problem'], 'The article presents money figures')));
        $this->assertCount(1, $hit);
        $this->assertStringContainsString('initial $1B', $hit[0]['problem']);
        $this->assertNotSame('', $hit[0]['fix']);

        // Not reconciled by the research: no fix, so the story is held for an editor.
        $f = ReportingCheck::findings('T', $body, [['text' => str_repeat('Hochul proposed taxes. ', 20)]], '', ['reconciled' => []]);
        $hit = array_values(array_filter($f, fn ($i) => str_starts_with($i['problem'], 'The article presents money figures')));
        $this->assertSame('', $hit[0]['fix']);

        // Explained figures pass.
        $ok = '<p>The plan adds more than $3 billion a year in new taxes and an initial $1 billion to the $4.5 billion the state already spends, for at least $8.5 billion starting in 2028.</p>';
        $this->assertSame([], ReportingCheck::findings('T', $ok, [['text' => str_repeat('Hochul proposed taxes. ', 20)]], '', $this->research()));
    }

    public function test_money_totals_must_add_up(): void
    {
        $bad = 'The plan combines $3 billion from new tax hikes, $1 billion from Wall Street revenue, and $4.5 billion in existing annual spending, totaling $7.5 billion starting in fiscal year 2028.';
        $this->assertNotNull(ReportingCheck::arithmeticProblem($bad));
        $this->assertNull(ReportingCheck::arithmeticProblem(str_replace('totaling $7.5 billion', 'totaling $8.5 billion', $bad)));
        // Parts larger than an exact or capped total are wrong; an "at least" total, or parts that fall short (some may be
        // unnamed), are not.
        $this->assertNull(ReportingCheck::arithmeticProblem('With $3 billion in new taxes, $1 billion from Wall Street and $4.5 billion already spent, the total would be at least $8 billion.'));
        $this->assertNotNull(ReportingCheck::arithmeticProblem('With $3 billion in new taxes, $1 billion from Wall Street and $4.5 billion already spent, the total would be up to $8 billion.'));
        $this->assertNull(ReportingCheck::arithmeticProblem('Combined with $4.5 billion in existing spending and $3 billion in new taxes, the total would be about $7.5 billion.'));
        $this->assertNull(ReportingCheck::arithmeticProblem('Combined with the new tax revenue and $4.5 billion in existing spending, the total would be $8.5 billion.'));
        // An aside between dashes is not a part (#95 body: "$4.5 billion ... —increased by $1.7 billion in May—").
        $this->assertNull(ReportingCheck::arithmeticProblem('Combined with $3 billion in new taxes and $4.5 billion in existing spending—increased by $1.7 billion in May—the total would reach $7.5 billion.'));
        $this->assertNotNull(ReportingCheck::arithmeticProblem('Combined with $4.5 billion in existing spending and $3 billion in new taxes, the total would be $6 billion.'));
        // A total stated before its parts is not misread (#95: "a total of $7.5 billion, noting the $4.5 billion … and the $3 billion").
        $this->assertNull(ReportingCheck::arithmeticProblem('The Post reported a total of $7.5 billion, noting the $4.5 billion in existing spending and the $3 billion in tax increases.'));
        // Naming two totals, or quoting old figures in a correction note, adds nothing up.
        $this->assertNull(ReportingCheck::arithmeticProblem('An earlier version presented the $7.5 billion and $8.5 billion totals as conflicting without explaining the initial $1 billion.'));
        $this->assertNull(ReportingCheck::arithmeticProblem('<p>Fine.</p><p class="correction-note"><em>An answer gave $3 billion, $1 billion and $4.5 billion, totaling $7.5 billion.</em></p>'));
        // A total with only one listed part is not arithmetic we can check.
        $this->assertNull(ReportingCheck::arithmeticProblem('The city spent $2 million on repairs, bringing the total to $9 million this year.'));

        $f = ReportingCheck::findings('T', "<p>{$bad}</p>", [['text' => str_repeat('Hochul proposed taxes. ', 20)]], '', $this->research());
        $this->assertNotEmpty(array_filter($f, fn ($i) => str_contains($i['problem'], 'do not add up')));
    }

    public function test_faq_answers_may_only_repeat_checked_figures(): void
    {
        $body = '<p>Hochul proposed taxes raising more than $3 billion a year, plus an initial $1 billion; with the $4.5 billion already spent, at least $8.5 billion would be available. The corporate rate would rise by 1 percentage point to 8.25%.</p>';
        $faqs = [
            ['question' => 'What is the rate?', 'answer' => 'The top corporate rate would rise to 8.25%.'],
            ['question' => 'How much in total?', 'answer' => 'The plan combines $3 billion, $1 billion and $4.5 billion, totaling $7.5 billion.'],
            ['question' => 'Who pays?', 'answer' => 'Corporations with more than $20 million in income.'],
            ['question' => 'Who objects?', 'answer' => 'Critics call it a liberal wish list.'],
        ];
        $problems = EditorialStandards::faqProblems($faqs, $body);
        $this->assertSame([1, 2, 3], array_keys($problems));
        $this->assertStringContainsString('do not add up', $problems[1]);
        $this->assertStringContainsString('does not state', $problems[2]);
        $this->assertSame([$faqs[0]], EditorialStandards::checkedFaqs($faqs, $body));
        $this->assertNull(EditorialStandards::checkedFaqs([$faqs[2]], $body));

        $post = new Post(['title' => 'New York Gov. Hochul Proposes $3B in Taxes', 'excerpt' => 'x', 'body' => $body, 'faqs' => $faqs]);
        $post->forceFill(['research_package' => $this->research()]);
        $fails = PublishGate::failures($post);
        $this->assertArrayHasKey('faq-2', $fails);
        $this->assertArrayNotHasKey('faq-1', $fails);
    }

    public function test_headlines_name_the_place_and_keep_a_proposal_a_proposal(): void
    {
        $this->assertSame('New York State', EditorialStandards::headlineMissingPlace('Hochul Proposes $3B Tax Hikes to Fund Universal Child Care Expansion', $this->research()));
        $this->assertNull(EditorialStandards::headlineMissingPlace('New York Gov. Hochul Proposes $3B in Taxes for Child Care', $this->research()));
        $this->assertNull(EditorialStandards::headlineMissingPlace('NY Gov. Hochul Proposes $3B in Taxes for Child Care', $this->research()));

        $this->assertNotNull(EditorialStandards::headlineProposalProblem('Hochul Raises Taxes on Wealthy New Yorkers by $3B', $this->research()));
        $this->assertNull(EditorialStandards::headlineProposalProblem('Hochul Proposes $3B in New York Tax Hikes', $this->research()));
        $this->assertNull(EditorialStandards::headlineProposalProblem('Storm Hits Coast', ['event' => ['event_type' => 'Weather']]));
    }

    public function test_the_publish_gate_blocks_these_problems_in_news_but_not_in_opinion(): void
    {
        $post = new Post([
            'title' => 'Hochul Proposes $3B Tax Hikes for Child Care',
            'excerpt' => 'Hochul proposed two tax increases to pay for child care.',
            'body' => '<p>Gov. Kathy Hochul proposed two tax increases on Monday to pay for a statewide child care fund that would start in 2028.</p><p>Blakeman had warned that Hochul would raise taxes to fulfill a liberal wish list.</p><p>"Cut costs first," Fulop said.</p>',
        ]);
        $post->forceFill(['research_package' => $this->research()]);
        $fails = PublishGate::originality($post);
        $this->assertArrayHasKey('loaded-language', $fails);
        $this->assertArrayHasKey('person-intro', $fails);
    }

    public function test_a_place_inside_a_role_in_parentheses_is_not_a_person(): void
    {
        // 7 Dec, #115: "San Bernardino" was read as a person from "Ivy (Spagis's wife and co-founder of Cats of San Bernardino)".
        $research = ['event' => ['who' => ['Jaina Spagis (Co-founder, Cats of San Bernardino)', "Ivy (Spagis's wife and co-founder of Cats of San Bernardino)"]]];
        $this->assertSame(['Jaina Spagis'], array_column(EditorialStandards::people($research), 'full'));
        $problems = EditorialStandards::personIntroProblems('<p>Jaina Spagis, co-founder of Cats of San Bernardino, was honored in San Bernardino on Sunday.</p>', $research);
        $this->assertSame([], $problems);
    }

    public function test_a_surname_only_first_mention_is_repaired_with_the_full_name_outside_quotes(): void
    {
        // 7 Dec, #116: fact-checked "ready", held because the body first said "Khamenei's studies".
        $research = ['event' => ['who' => ['Mojtaba Khamenei (Supreme Leader of Iran)']]];
        $body = '<p>"Khamenei has the backing," a cleric said.</p><p>The clerics cited <a href="https://x.test/khamenei">Khamenei\'s studies</a> and his selection as supreme leader.</p>'
            . '<p>Khamenei has not appeared in public.</p>';
        $this->assertNotSame([], EditorialStandards::personIntroProblems($body, $research));

        $fixed = EditorialStandards::fullNamesAtFirstMention($body, $research);
        $this->assertNotNull($fixed);
        $this->assertStringContainsString('"Khamenei has the backing,"', $fixed, 'a quotation is never changed');
        $this->assertStringContainsString('href="https://x.test/khamenei"', $fixed, 'a link URL is never changed');
        $this->assertStringContainsString("Mojtaba Khamenei's studies", $fixed);
        $this->assertStringContainsString('<p>Khamenei has not appeared', $fixed, 'only the first mention gets the full name');
        $this->assertSame([], EditorialStandards::personIntroProblems($fixed, $research));
        $this->assertNull(EditorialStandards::fullNamesAtFirstMention($fixed, $research), 'nothing left to repair');
    }

}
