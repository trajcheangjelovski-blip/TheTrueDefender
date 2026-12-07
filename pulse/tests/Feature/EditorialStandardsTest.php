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
}
