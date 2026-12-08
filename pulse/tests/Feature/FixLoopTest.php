<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\Rewriter;
use App\Support\FlaggedClaimRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The fact-check correction loop on the local model:
 *  - a "ready" draft with only minor findings is not rewritten (rewrites shrank articles);
 *  - a fix pass that makes the draft worse is thrown away, the best version is kept;
 *  - an excerpt that repeats the lead is replaced in code by a checked sentence (a "ready"
 *    Schumer story stayed blocked by its excerpt until it went stale);
 *  - the sentence remover finds claims by the phrase a finding quotes, and removes what it
 *    can locate when a re-check then passes the article;
 *  - "minor findings" that say the claim is supported are dropped.
 */
class FixLoopTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCES = [['name' => 'CBS News', 'url' => 'https://www.cbsnews.com/a', 'text' => 'Hasan was executed at Fort Leavenworth. Courts denied last-minute stay bids.']];

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::put('wording_blocks_publish', '1');   // these tests are about the wording rules themselves
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function draft(array $over = []): array
    {
        return $over + [
            'headline' => 'Army carries out first military execution in decades at Fort Leavenworth',
            'excerpt' => 'A different summary of the execution that names the officials who announced it afterwards.',
            'body' => '<p>The Army carried out the execution at Fort Leavenworth on Saturday afternoon, officials said.</p>'
                . '<p>Lawyers for the condemned man had asked a lower court in Kansas to halt the execution on Friday night. '
                . 'Courts denied the last-minute requests to stop the execution before it went ahead as scheduled.</p>'
                . '<p>Acting Army Secretary Adam Telle announced the time of death to reporters gathered outside the prison gates.</p>',
            'story_type' => 'crime', 'meta_title' => 'M', 'meta_description' => 'D', 'takeaways' => [],
            'corrections' => [], 'change_summary' => '',
        ];
    }

    private function fc(string $verdict, array $issues = [], array $unverified = []): array
    {
        return ['verdict' => $verdict, 'claims_checked' => 8, 'issues' => $issues, 'unverified' => $unverified,
            'critical' => count(array_filter($issues, fn ($i) => $i['severity'] === 'critical')),
            'source_conflicts' => [], 'source_support' => [], 'sensitive' => false, 'summary' => ''];
    }

    private function critical(string $claim): array
    {
        return ['claim' => $claim, 'problem' => 'No source states this.', 'severity' => 'critical', 'fix' => 'Remove it.'];
    }

    private function runLoop(array $draft, array $checks, array $fixes = []): array
    {
        $checker = \Mockery::mock(FactChecker::class);
        $checker->shouldReceive('check')->times(count($checks))->andReturnValues($checks);
        $this->app->instance(FactChecker::class, $checker);

        $writer = \Mockery::mock(Rewriter::class)->makePartial();
        if ($fixes) {
            $writer->shouldReceive('writeArticle')->times(count($fixes))->andReturnValues($fixes);
        } else {
            $writer->shouldNotReceive('writeArticle');
        }
        $this->app->instance(Rewriter::class, $writer);

        $method = new \ReflectionMethod(EditorialPipeline::class, 'checkAndFix');
        $method->setAccessible(true);

        return $method->invoke(app(EditorialPipeline::class), new AiClient, $draft, self::SOURCES, null);
    }

    public function test_a_ready_draft_with_only_minor_findings_is_not_rewritten(): void
    {
        $minor = ['claim' => 'officials said', 'problem' => 'Name the officials.', 'severity' => 'minor', 'fix' => 'Name them.'];
        [$draft, $fc] = $this->runLoop($this->draft(), [$this->fc('ready', [$minor])]);

        $this->assertSame('ready', $fc['verdict']);
        $this->assertSame($this->draft()['body'], $draft['body']);
    }

    public function test_a_fix_pass_that_makes_the_draft_worse_is_thrown_away(): void
    {
        Setting::put('max_fix_passes', '1');
        $worse = $this->draft(['body' => '<p>Mike Hasan, a former major from Virginia, was executed on Dec. 4, 2026, before 300 people.</p>']);

        [$draft, $fc] = $this->runLoop(
            $this->draft(),
            [$this->fc('needs_rewrite', [$this->critical('on Saturday afternoon')]),
             $this->fc('needs_rewrite', [$this->critical('Mike Hasan'), $this->critical('Virginia'), $this->critical('300 people')])],
            [$worse],
        );

        $this->assertStringNotContainsString('Mike Hasan', $draft['body'], 'the worse rewrite is discarded');
        $this->assertStringContainsString('Adam Telle', $draft['body'], 'the best version is the one that continues');
    }

    public function test_an_excerpt_that_repeats_the_lead_is_replaced_by_a_checked_sentence_without_a_rewrite(): void
    {
        $draft = $this->draft(['excerpt' => 'The Army carried out the execution at Fort Leavenworth on Saturday afternoon, officials said.']);

        [$out, $fc] = $this->runLoop($draft, [$this->fc('ready')]);

        $this->assertSame('ready', $fc['verdict']);
        $this->assertNotSame($draft['excerpt'], $out['excerpt']);
        $this->assertStringContainsString($out['excerpt'], strip_tags($out['body']), 'the new excerpt is a sentence of the checked article');
    }

    public function test_the_remover_finds_a_claim_by_the_phrase_the_finding_quotes(): void
    {
        $fc = $this->fc('needs_rewrite', [$this->critical("The article states the emergency request was filed in a 'lower court in Kansas'. Source 2 does not say which court.")]);

        $out = FlaggedClaimRemover::apply($this->draft(), $fc, self::SOURCES, null);

        $this->assertNotNull($out);
        [$draft, $after] = $out;
        $this->assertStringNotContainsString('lower court in Kansas', $draft['body']);
        $this->assertStringContainsString('Courts denied the last-minute requests', $draft['body'], 'only the flagged sentence goes');
        $this->assertSame('ready', $after['verdict']);
        $this->assertCount(1, $after['auto_removed']);
    }

    public function test_located_claims_are_removed_when_a_re_check_then_passes_the_article(): void
    {
        Setting::put('max_fix_passes', '0');
        $blocked = $this->fc('needs_research',
            [$this->critical("The article says the request went to a 'lower court in Kansas'.")],
            ['Whether the execution drew a bipartisan backlash over plans to livestream it']);   // not in the article: can't be located

        [$draft, $fc] = $this->runLoop($this->draft(), [$blocked, $this->fc('ready')]);

        $this->assertSame('ready', $fc['verdict']);
        $this->assertStringNotContainsString('lower court in Kansas', $draft['body']);
        $this->assertCount(1, $fc['auto_removed']);
    }

    public function test_the_partial_removal_is_rejected_when_the_re_check_still_blocks(): void
    {
        Setting::put('max_fix_passes', '0');
        $blocked = $this->fc('needs_research',
            [$this->critical("The article says the request went to a 'lower court in Kansas'.")],
            ['Whether the execution drew a bipartisan backlash over plans to livestream it']);

        [$draft, $fc] = $this->runLoop($this->draft(), [$blocked, $blocked]);

        $this->assertSame('needs_research', $fc['verdict']);
        $this->assertStringContainsString('lower court in Kansas', $draft['body'], 'nothing is changed when the re-check fails');
    }

    public function test_minor_findings_that_say_the_claim_is_supported_are_not_findings(): void
    {
        foreach (['Source 1 says both saw no blood. This is supported. No error.', 'The article attributes surreal to Tomlinson. This is supported.',
            'Both sources give 13 dead. This is consistent.', 'Source 2 names Telle. The claim is supported by source 2.'] as $p) {
            $this->assertTrue(FactChecker::saysNoProblem($p), $p);
        }
        foreach (['Source 1 says 1:17 p.m.; the article says 1:14 p.m. This is a real discrepancy.', 'No source names the suspect.',
            'The quotation is not supported by either source.', 'Source 2 says four fired live rounds; the article says five.'] as $p) {
            $this->assertFalse(FactChecker::saysNoProblem($p), $p);
        }
    }

    public function test_a_fix_pass_shows_the_writer_the_current_excerpt(): void
    {
        $user = '';
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->once()->andReturnUsing(function ($stage, $system, $u) use (&$user) {
            $user = $u;

            return null;
        });

        app(Rewriter::class)->writeArticle($ai, 'fix', ['title' => 'T', 'sources' => self::SOURCES, 'draft' => '<p>Body.</p>',
            'excerpt' => 'The excerpt that repeats the lead.', 'feedback' => '- [MUST FIX] The excerpt repeats the lead.']);

        $this->assertStringContainsString('CURRENT EXCERPT', $user);
        $this->assertStringContainsString('The excerpt that repeats the lead.', $user);
    }


    public function test_a_checked_story_that_only_breaks_a_wording_rule_gets_one_more_pass(): void
    {
        // 7 Dec: #112 was fact-checked "ready" but held for the stock phrase "according to reports" after the one
        // fix pass, so its research and checks were wasted. One more pass is allowed for wording alone.
        Setting::put('max_fix_passes', '1');
        $body = $this->draft()['body'];
        $start = $this->draft(['body' => str_replace('officials said.', 'according to reports.', $body)]);
        $clean = $this->draft(['body' => str_replace('officials said.', 'Army officials said.', $body)]);

        [$draft, $fc] = $this->runLoop($start,
            [$this->fc('needs_rewrite', [$this->critical('on Saturday afternoon')]), $this->fc('ready'), $this->fc('ready')],
            [$start, $clean]);

        $this->assertSame('ready', $fc['verdict']);
        $this->assertStringNotContainsString('according to reports', $draft['body']);
    }

    // 8 Dec 2026: surgical first — flagged sentences are removed before any whole-article rewrite.

    public function test_a_located_critical_claim_is_removed_without_a_rewrite(): void
    {
        [$draft, $fc] = $this->runLoop(
            $this->draft(),
            [$this->fc('needs_rewrite', [$this->critical('Acting Army Secretary Adam Telle announced the time of death')])],
        );   // no writer call allowed, no second check

        $this->assertSame('ready', $fc['verdict']);
        $this->assertStringNotContainsString('Adam Telle', $draft['body']);
        $this->assertStringContainsString('The Army carried out the execution at Fort Leavenworth', $draft['body'], 'the lead stays');
    }

    public function test_a_flagged_lead_is_never_cut_and_falls_back_to_a_rewrite(): void
    {
        Setting::put('max_fix_passes', '1');
        $rewrite = $this->draft(['body' => str_replace('on Saturday afternoon', 'on Saturday', $this->draft()['body'])]);
        [$draft, $fc] = $this->runLoop(
            $this->draft(),
            [$this->fc('needs_rewrite', [$this->critical('on Saturday afternoon')]), $this->fc('ready')],
            [$rewrite],
        );

        $this->assertSame('ready', $fc['verdict']);
        $this->assertStringContainsString('The Army carried out the execution at Fort Leavenworth on Saturday,', $draft['body']);
    }
}
