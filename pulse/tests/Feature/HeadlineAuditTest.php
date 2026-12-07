<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Support\ExactQuoteVerifier;
use App\Support\HeadlineClaimCheck;
use App\Support\LeadCheck;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 7 Dec 2026 audit: "Thomas Begay, Last Original Navajo Code Talker, Dies at 101" was published although every
 * source said "one of the last surviving Navajo Code Talkers" (he was not one of the original 29), the article
 * had lost its opening paragraph, and the SEO step then suggested "Last Navajo Code Talker". These tests pin
 * the deterministic checks added for factual contradictions, misleading headlines, outdated news and
 * fabricated quotations.
 */
class HeadlineAuditTest extends TestCase
{
    use RefreshDatabase;

    /** Source texts in the shape of the wire reports (paraphrased fixtures). */
    private function sources(): array
    {
        return [
            ['text' => 'Thomas Begay, one of the last surviving Navajo Code Talkers from World War II, has died. He was roughly 101. '
                . 'Begay was among some 400 Navajo men recruited by the Marine Corps to learn a code based on the Navajo language. '
                . 'Surviving members of the original 29 who developed the code received Congressional Gold Medals in 2001, while other '
                . 'Navajo Code Talkers, including Begay, received Silver Medals.'],
            ['text' => "Begay's death leaves former Navajo Nation Chairman Peter MacDonald as the last surviving Navajo Code Talker, "
                . 'his son said. "He was always proud of the Navajo Code Talkers and their legacy," Ron Begay said.'],
        ];
    }

    private function body(string $lead = 'Thomas Begay, one of the last surviving Navajo Code Talkers of World War II, died Sunday at his home in Albuquerque. He was roughly 101.'): string
    {
        return "<p>{$lead}</p><p>His son said former Navajo Nation Chairman Peter MacDonald is now the last surviving Navajo Code Talker.</p>";
    }

    public function test_the_published_headline_is_caught_and_the_corrected_one_passes(): void
    {
        $bad = HeadlineClaimCheck::findings('Thomas Begay, Last Original Navajo Code Talker, Dies at 101', $this->body(), $this->sources());
        $this->assertNotEmpty($bad);
        $this->assertSame('critical', $bad[0]['severity']);
        $this->assertStringContainsString('last original navajo', $bad[0]['problem']);
        $this->assertStringContainsString('one of the last surviving navajo', $bad[0]['problem'], 'the fix quotes the sources\' wording');

        $this->assertSame([], HeadlineClaimCheck::findings('Thomas Begay, One of the Last Navajo Code Talkers, Dies at 101', $this->body(), $this->sources()));
    }

    public function test_one_of_the_last_never_backs_the_last_and_another_persons_sentence_does_not_count(): void
    {
        // "Begay … the last surviving Navajo Code Talker" is true only of MacDonald: the SEO suggestion of 7 Dec.
        $article = 'Thomas Begay, One of the Last Navajo Code Talkers, Dies at 101. ' . strip_tags(str_replace('</p>', '</p> ', $this->body()));
        $this->assertNotEmpty(HeadlineClaimCheck::unsupportedAbsolutes('Thomas Begay: Last Navajo Code Talker Dies at 101', $article));
        $this->assertSame([], HeadlineClaimCheck::unsupportedAbsolutes('Thomas Begay, One of the Last Navajo Code Talkers, Dies', $article));
        $this->assertSame([], HeadlineClaimCheck::unsupportedAbsolutes('Peter MacDonald Is Now the Last Surviving Navajo Code Talker', $article),
            'the claim about the right person is backed');
    }

    public function test_the_headline_and_body_must_agree_and_headline_figures_need_a_source(): void
    {
        $noFigure = HeadlineClaimCheck::findings('Thomas Begay, One of the Last Navajo Code Talkers, Dies at 101',
            '<p>Thomas Begay, a Marine who served at Iwo Jima, died Sunday at his home in Albuquerque, his family said.</p>', $this->sources());
        $this->assertNotEmpty($noFigure);
        $this->assertStringContainsString('body', $noFigure[0]['problem']);

        $wrongAge = HeadlineClaimCheck::findings('Thomas Begay, One of the Last Navajo Code Talkers, Dies at 102', $this->body(), $this->sources());
        $this->assertStringContainsString('"102", which no source states', $wrongAge[0]['problem']);
    }

    public function test_ordinary_phrases_are_not_superlative_claims(): void
    {
        $this->assertSame([], HeadlineClaimCheck::absoluteClaims('Senate passed the bill last week; first lady attends'));
        $this->assertSame([], HeadlineClaimCheck::findings('Senate Votes on Budget Last Week', '<p>The Senate voted on the budget last week, leaders said.</p>',
            [['text' => 'The Senate voted on the budget last week.']]));
    }

    public function test_a_lost_lead_paragraph_is_a_publishing_failure(): void
    {
        $this->assertNotNull(LeadCheck::missingLead('<p>He was roughly 101 years old.</p><p>Begay served at Iwo Jima.</p>'));
        $this->assertNull(LeadCheck::missingLead($this->body()));

        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);
        $post = new Post(['title' => 'Thomas Begay dies', 'body' => '<p>He was roughly 101 years old.</p>', 'category_id' => $cat->id]);
        $this->assertArrayHasKey('lead-missing', PublishGate::originality($post));
    }

    public function test_outreach_credited_to_another_outlet_is_not_our_outreach(): void
    {
        $this->assertFalse(PublishGate::impliesOutreach('the new york post noted that texas a&m did not respond to requests for comment.'));
        $this->assertTrue(PublishGate::impliesOutreach('texas a&m did not respond to requests for comment.'));
        $this->assertTrue(PublishGate::impliesOutreach('we reached out to the university, which said nothing.'));
    }

    public function test_a_fabricated_quotation_is_flagged(): void
    {
        $body = '<p>"I never wanted any medal for what we did," Begay said.</p>';
        $findings = ExactQuoteVerifier::findings($body, $this->sources());
        $this->assertNotEmpty($findings);
        $this->assertSame('critical', $findings[0]['severity']);
        $this->assertSame([], ExactQuoteVerifier::findings('<p>"He was always proud of the Navajo Code Talkers and their legacy," Ron Begay said.</p>', $this->sources()));
    }

    public function test_the_scorecard_blocks_outdated_news_and_a_critical_error_whatever_the_score(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 15:00:00', 'UTC'));
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);
        $base = ['title' => 'Thomas Begay, One of the Last Navajo Code Talkers, Dies at 101', 'slug' => 'b-' . uniqid(), 'status' => 'draft',
            'body' => $this->body() . str_repeat('<p>Begay served with the 5th Marine Division at Iwo Jima and later in Korea, his family said.</p>', 40),
            'category_id' => $cat->id, 'review_status' => 'ready', 'seo_score' => 85, 'faqs' => [['question' => 'q', 'answer' => 'a']],
            'research_package' => ['verification' => ['decision' => 'verified']], 'source_published_at' => now()->subHour(),
            'fact_check' => ['verdict' => 'ready', 'claims_checked' => 30, 'critical' => 0, 'issues' => []]];

        $good = PublishGate::scorecard(Post::create($base));
        $this->assertFalse($good['blocked']);
        $this->assertTrue($good['checks']['headline_accuracy']['pass']);

        $old = PublishGate::scorecard(Post::create(['slug' => 'o-' . uniqid(), 'source_published_at' => now()->subDays(3)] + $base));
        $this->assertTrue($old['blocked']);
        $this->assertContains('news_freshness', $old['critical_failed']);

        $wrong = $base;
        $wrong['slug'] = 'w-' . uniqid();
        $wrong['fact_check'] = ['verdict' => 'needs_rewrite', 'claims_checked' => 30, 'critical' => 1, 'issues' => [[
            'claim' => 'x', 'problem' => 'The headline says "last original navajo", but no source says that about this subject.', 'severity' => 'critical', 'fix' => 'y']]];
        $card = PublishGate::scorecard(Post::create($wrong));
        $this->assertTrue($card['blocked'], 'a high overall score never overrides a critical factual error');
        $this->assertContains('headline_accuracy', $card['critical_failed']);
        $this->assertGreaterThanOrEqual(50, $card['score']);
        Carbon::setTestNow();
    }
}
