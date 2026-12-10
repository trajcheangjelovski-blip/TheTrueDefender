<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\Rewriter;
use App\Support\EditorialPolicy;
use App\Support\EditorialStandards;
use App\Support\PublishGate;
use App\Support\WriterV2;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 10 Dec 2026: a review of 51 published articles averaged 5.5/10. Writer v2 writes the evidence first and the
 * headline, summary, social post and FAQs last, from the finished body; the checks below catch what slipped through
 * (research notes in public text, summaries that need earlier context, cut-off social posts).
 */
class WriterV2Test extends TestCase
{
    use RefreshDatabase;

    private const PARA = 'County officials confirmed repairs were completed Friday and the bridge reopened after inspectors checked each support and the roadway surface.';

    protected function tearDown(): void
    {
        WriterV2::force(null);
        EditorialPolicy::useFile(null);
        parent::tearDown();
    }

    private function body(): string
    {
        return str_repeat('<p>' . self::PARA . '</p>', 12);
    }

    private function sources(): array
    {
        return [['name' => 'County', 'url' => 'https://county.gov/n', 'text' => strip_tags($this->body())]];
    }

    private function v2Reply(array $over = []): array
    {
        return $over + [
            'status' => 'ready', 'reporting_gaps' => [],
            'newest_development' => ['what' => 'The bridge reopened.', 'when' => 'Friday', 'confirmed_by' => 'County officials', 'evidence' => 'the bridge reopened'],
            'story_type' => 'breaking', 'body' => $this->body(), 'headline' => 'County reopens bridge after repairs',
            'excerpt' => 'County officials reopened the bridge on Friday after inspectors checked each support.',
            'social_text' => 'County officials reopened the bridge Friday after inspectors checked each support and the roadway.',
            'faqs' => [['question' => 'When did the bridge reopen?', 'answer' => 'On Friday, after repairs were completed.']],
            'meta_title' => 'County reopens bridge after repairs', 'meta_description' => 'County officials reopened the bridge on Friday after inspectors checked each support and the roadway surface, ending the closure.',
            'corrections' => [], 'change_summary' => '', 'update_note' => '',
        ];
    }

    public function test_the_next_policy_loads_with_its_version_and_keeps_every_tested_rule(): void
    {
        EditorialPolicy::useFile('policy-next.md');
        $this->assertSame('2026.12.10-1', EditorialPolicy::version());
        $text = EditorialPolicy::text();
        foreach (['Work in this order on every article', 'Write the headline, summary, search title, social post and FAQs LAST', 'Read it as a reader would',
            'Never mention our research process', 'make sense alone on a card or in search', 'Sentence case',
            // rules other tests and prompts rely on
            'Accuracy (non-negotiable)', 'court costs, fines and', 'planned, attempted and completed', 'a pilot arrested before a flight did not fly',
            'headline, summary, URL and body state the same verified facts', 'Tags name what the article is actually about', 'consult the',
            'Report polls precisely', 'Keep three layers apart', 'Petitions: say which organization', 'Scheduled events (votes, elections, rulings)',
            'Do not end by repeating the headline', 'look for the primary record', 'Developing news changes through the day',
            'Compare every quantity WITH its unit', 'Find and credit the ORIGINAL reporting', 'Never combine similar people',
            'Two different figures are not a contradiction', 'comes in waves or stages', 'establishes what that party said',
            'Before adding background', 'Do not link a person', 'Keep each statement with the occasion and date',
            'performance improvement period', 'needs_reporting'] as $rule) {
            $this->assertStringContainsString($rule, $text);
        }
        $this->assertStringContainsString('EDITORIAL POLICY v2026.12.10-1', EditorialPolicy::forPrompt());

        EditorialPolicy::useFile(null);
        preg_match('/^version:\s*(\S+)/m', (string) file_get_contents(resource_path('editorial/policy.md')), $live);
        $this->assertSame($live[1], EditorialPolicy::version(), 'back to the live policy');

        $this->expectException(\InvalidArgumentException::class);
        EditorialPolicy::useFile('../.env');
    }

    public function test_v2_writes_the_evidence_first_and_the_packaging_after_the_body(): void
    {
        WriterV2::force(true);
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->once()->withArgs(function ($stage, $system, $user, $props) {
            $k = array_flip(array_keys($props));
            $this->assertLessThan($k['body'], $k['newest_development']);
            foreach (['headline', 'excerpt', 'social_text', 'faqs'] as $after) {
                $this->assertGreaterThan($k['body'], $k[$after], "{$after} is written after the body");
            }
            $this->assertStringContainsString('FILL THE FIELDS IN ORDER', $system);
            $this->assertStringContainsString('READER TEST', $system);

            return true;
        })->andReturn($this->v2Reply());

        $draft = app(Rewriter::class)->writeArticle($ai, 'new', ['title' => 'Bridge', 'sources' => $this->sources()]);
        $this->assertSame('County reopens bridge after repairs', $draft['headline']);
        $this->assertStringStartsWith('County officials reopened the bridge Friday', $draft['social_text']);
        $this->assertCount(1, $draft['faqs']);
        $this->assertSame('The bridge reopened.', $draft['newest_development']['what']);
    }

    public function test_the_original_writer_is_unchanged_while_the_switch_is_off(): void
    {
        WriterV2::force(false);
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->once()->withArgs(function ($stage, $system, $user, $props) {
            $k = array_flip(array_keys($props));
            $this->assertLessThan($k['body'], $k['headline']);
            $this->assertArrayNotHasKey('social_text', $props);
            $this->assertArrayNotHasKey('newest_development', $props);
            $this->assertStringNotContainsString('FILL THE FIELDS IN ORDER', $system);

            return true;
        })->andReturn($this->v2Reply());

        $draft = app(Rewriter::class)->writeArticle($ai, 'new', ['title' => 'Bridge', 'sources' => $this->sources()]);
        $this->assertArrayNotHasKey('social_text', $draft);
        $this->assertArrayNotHasKey('faqs', $draft);
    }

    public function test_a_broken_social_post_from_the_writer_is_left_empty_for_the_publisher(): void
    {
        WriterV2::force(true);
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->once()->andReturn($this->v2Reply(['social_text' => 'Gov.']));
        $draft = app(Rewriter::class)->writeArticle($ai, 'new', ['title' => 'Bridge', 'sources' => $this->sources()]);
        $this->assertSame('', $draft['social_text']);
    }

    public function test_research_notes_in_public_text_block_publication(): void
    {
        foreach (['Police said it happened just after 3 p.m. (Source 4) or just before (Source 1).', 'began searching Monday, according to Source 4.',
            'One account notes that the car was found.', 'The suspect fled, according to the research.', 'Sources 2 and 3 disagree on the time.'] as $text) {
            $this->assertNotNull(EditorialStandards::internalNote($text), $text);
        }
        foreach (['The Source of the Nile documentary aired.', 'Proposition 4 passed with 52%.', 'Police said four people were hurt, a source said.'] as $text) {
            $this->assertNull(EditorialStandards::internalNote($text), $text);
        }
        $post = new Post(['title' => 'Columbus shooting near school', 'excerpt' => 'Police in Columbus said a man was shot near Weinland Park Elementary School.',
            'body' => '<p>Police said the shooting happened just after 3 p.m. (Source 4) near Weinland Park Elementary School in Columbus.</p>']);
        $this->assertArrayHasKey('internal-note', PublishGate::originality($post));
        $this->assertFalse(PublishGate::isSoft('internal-note'), 'a research note always blocks');
    }

    public function test_a_summary_that_needs_earlier_text_is_flagged_and_replaced_from_the_body(): void
    {
        foreach (['At that time, the board allowed him to remain employed while he underwent counseling.',
            'The incident occurred Tuesday afternoon near Weinland Park Elementary School in Columbus.', 'He said the plan would cut costs.'] as $excerpt) {
            $this->assertTrue(EditorialStandards::excerptNeedsContext($excerpt), $excerpt);
        }
        foreach (['Promise Keepers fired CEO Shane Winnings after its board found misconduct involving a second woman.',
            'This week, the Senate passed the spending bill 52-48.', 'Itasca County officials reopened the road.'] as $excerpt) {
            $this->assertFalse(EditorialStandards::excerptNeedsContext($excerpt), $excerpt);
        }

        $body = '<p>Promise Keepers fired its chief executive, Shane Winnings, on Tuesday after the board said it found misconduct involving a second woman.</p>'
            . '<p>The board said Winnings had not been transparent about the second relationship when it first reviewed his conduct earlier this year.</p>'
            . '<p>Board chairman Ken Harrison said the ministry would begin a national search for a new chief executive in January.</p>';
        $draft = ['headline' => 'Promise Keepers fires CEO Shane Winnings', 'body' => $body,
            'excerpt' => 'At that time, the board allowed him to remain employed while he underwent counseling.'];
        $wordingOf = fn (array $d) => PublishGate::originality(new Post(['title' => $d['headline'], 'body' => $d['body'], 'excerpt' => $d['excerpt']]));
        $this->assertArrayHasKey('excerpt-fragment', $wordingOf($draft));

        $fixed = EditorialPipeline::excerptFromBody($draft, $wordingOf($draft), $wordingOf);
        $this->assertNotNull($fixed);
        $this->assertFalse(EditorialStandards::excerptNeedsContext($fixed['excerpt']));
        $this->assertArrayNotHasKey('excerpt-fragment', $wordingOf($fixed));
    }

    public function test_cut_off_social_posts_are_caught_and_the_fallback_keeps_whole_sentences(): void
    {
        foreach (['Gov.', '', 'President Trump signed the order on', 'and then the council voted to approve the plan for the new stadium.'] as $bad) {
            $this->assertNotNull(EditorialStandards::socialTextProblem($bad), $bad);
        }
        foreach (["Jon Favreau argues the U.S. isn't ready for a far-left president after AOC opts for Senate in 2028 🇺🇸",
            'Marion County staff member found to have patted pockets in violation of policy after mother homeschools son'] as $ok) {
            $this->assertNull(EditorialStandards::socialTextProblem($ok), $ok);
        }
        $excerpt = 'Gov. Kathy Hochul signed the budget on Tuesday. The plan adds $2 billion for transit and expands child care subsidies across the state by 2028.';
        $this->assertSame('Gov. Kathy Hochul signed the budget on Tuesday.', EditorialStandards::sentencesWithin($excerpt, 120));
        $this->assertSame('', EditorialStandards::sentencesWithin($excerpt, 20));
    }

    public function test_the_fact_check_reads_the_social_post_and_runs_the_reader_test_under_v2(): void
    {
        $seen = [];
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->andReturnUsing(function ($stage, $system, $user) use (&$seen) {
            $seen[] = ['system' => $system, 'user' => $user];

            return ['claims_checked' => 2, 'issues' => [], 'source_conflicts' => [], 'unverified' => [], 'sensitive' => false, 'summary' => 'ok'];
        });
        $sources = [['name' => 'County', 'url' => 'https://county.gov/n', 'text' => str_repeat(self::PARA . ' ', 6)]];

        WriterV2::force(false);
        app(FactChecker::class)->check($ai, 'County reopens bridge', '<p>' . self::PARA . '</p>', $sources, null, false, null, 'The bridge reopened Friday.', 'County reopens the bridge Friday after repairs and inspections.');
        $v1 = $seen;
        $seen = [];
        WriterV2::force(true);
        app(FactChecker::class)->check($ai, 'County reopens bridge', '<p>' . self::PARA . '</p>', $sources, null, false, null, 'The bridge reopened Friday.', 'County reopens the bridge Friday after repairs and inspections.');

        $this->assertNotEmpty($v1);
        $this->assertNotEmpty($seen);
        $this->assertStringContainsString('SOCIAL POST: County reopens the bridge Friday', $v1[0]['user']);
        $this->assertStringNotContainsString('READER TEST', $v1[0]['system']);
        $this->assertStringContainsString('READER TEST', $seen[0]['system']);
    }

    public function test_the_learned_style_guide_may_not_recommend_curiosity_gaps(): void
    {
        $code = file_get_contents(base_path('app/Console/Commands/StyleLearn.php'));
        $this->assertStringContainsString('NEVER recommend curiosity', $code);
        $this->assertStringNotContainsString('curiosity gap, etc.', $code);
    }
}
