<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\Rewriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec 2026, #174: blocked only by its headline ("First Far-Right Governor" where the sources say "first far-right
 * state government"); whole-article fix passes kept the headline. A headline-only finding now gets a new headline.
 */
class HeadlineFixTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCES = [['name' => 'CBS News', 'url' => 'https://www.cbsnews.com/a', 'text' => 'Hasan was executed at Fort Leavenworth. Courts denied last-minute stay bids.']];

    private const HEADLINE = 'Army carries out first military execution in decades at Fort Leavenworth';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function draft(): array
    {
        return [
            'headline' => self::HEADLINE,
            'excerpt' => 'A different summary of the execution that names the officials who announced it afterwards.',
            'body' => '<p>The Army carried out the execution at Fort Leavenworth on Saturday afternoon, officials said.</p>'
                . '<p>Lawyers for the condemned man had asked a lower court in Kansas to halt the execution on Friday night. '
                . 'Courts denied the last-minute requests to stop the execution before it went ahead as scheduled.</p>'
                . '<p>Acting Army Secretary Adam Telle announced the time of death to reporters gathered outside the prison gates.</p>',
            'story_type' => 'crime', 'meta_title' => 'M', 'meta_description' => 'D', 'takeaways' => [],
            'corrections' => [], 'change_summary' => '',
        ];
    }

    private function fc(string $verdict, array $issues = []): array
    {
        return ['verdict' => $verdict, 'claims_checked' => 8, 'issues' => $issues, 'unverified' => [],
            'critical' => count(array_filter($issues, fn ($i) => $i['severity'] === 'critical')),
            'source_conflicts' => [], 'source_support' => [], 'sensitive' => false, 'summary' => ''];
    }

    private function headlineIssue(): array
    {
        return ['claim' => self::HEADLINE, 'severity' => 'critical', 'fix' => 'Rewrite the headline.',
            'problem' => 'The headline says "first military execution", but no source says that about this subject.'];
    }

    private function runFix(array $checks, string $newHeadline, bool $rewrite = false): array
    {
        $checker = \Mockery::mock(FactChecker::class);
        $checker->shouldReceive('check')->times(count($checks))->andReturnValues($checks);
        $this->app->instance(FactChecker::class, $checker);
        $writer = \Mockery::mock(Rewriter::class)->makePartial();
        $rewrite ? $writer->shouldReceive('writeArticle')->andReturn(null) : $writer->shouldNotReceive('writeArticle');
        $this->app->instance(Rewriter::class, $writer);

        $ai = \Mockery::mock(AiClient::class)->makePartial();
        $ai->shouldReceive('json')->with('headline_fix', \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any())
            ->once()->andReturn(['headline' => $newHeadline]);

        $method = new \ReflectionMethod(EditorialPipeline::class, 'checkAndFix');
        $method->setAccessible(true);

        return $method->invoke(app(EditorialPipeline::class), $ai, $this->draft(), self::SOURCES, null);
    }

    public function test_a_story_blocked_only_by_its_headline_gets_a_new_headline_not_a_rewrite(): void
    {
        Setting::put('max_fix_passes', '1');
        [$draft, $fc] = $this->runFix([$this->fc('needs_rewrite', [$this->headlineIssue()]), $this->fc('ready')], 'Army carries out execution at Fort Leavenworth');

        $this->assertSame('ready', $fc['verdict']);
        $this->assertSame('Army carries out execution at Fort Leavenworth', $draft['headline']);
        $this->assertSame($this->draft()['body'], $draft['body'], 'the article is unchanged');
    }

    public function test_a_new_headline_that_repeats_the_problem_is_not_used(): void
    {
        Setting::put('max_fix_passes', '1');
        // "first" again: the code check rejects it before any re-check; the normal fix pass runs instead.
        [$draft, $fc] = $this->runFix([$this->fc('needs_rewrite', [$this->headlineIssue()])], 'Army holds first execution at Fort Leavenworth', true);

        $this->assertSame(self::HEADLINE, $draft['headline']);
        $this->assertSame('needs_rewrite', $fc['verdict']);
    }
}
