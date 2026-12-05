<?php

namespace Tests\Feature;

use App\Services\AiClient;
use App\Services\Rewriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The writer is told not to add names, titles, dates, years or quotes that no source
 * states, both when writing a story and in fact-check fix passes.
 */
class WriterStrictRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @return array<string,array{0:string}> */
    public static function modes(): array
    {
        return ['new story' => ['new'], 'fix pass' => ['fix']];
    }

    #[DataProvider('modes')]
    public function test_the_writer_prompt_carries_the_strict_fact_rules(string $mode): void
    {
        $prompts = [];
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->once()->andReturnUsing(function ($stage, $system, $user) use (&$prompts) {
            $prompts = ['system' => $system, 'user' => $user];

            return [
                'status' => 'ready', 'reporting_gaps' => [], 'story_type' => 'political',
                'headline' => 'Tribe cancels border talks', 'excerpt' => 'The tribe cancelled talks.',
                'body' => '<p>' . str_repeat('The tribal chairman said the talks were cancelled after the agency confirmed its plan. ', 20) . '</p>',
                'meta_title' => 'Tribe cancels talks', 'meta_description' => 'The tribe cancelled border talks.',
                'corrections' => [], 'change_summary' => '', 'update_note' => '',
            ];
        });

        $brief = [
            'title' => 'Tribe cancels border talks', 'category' => 'politics',
            'sources' => [['name' => 'Example News', 'url' => 'https://example.com/a', 'text' => 'Mullin said in a Wednesday statement that the wall will be built. In June, the tribe sued.']],
            'feedback' => '1. [critical] The article adds the first name "Mike" and the title "House Speaker".',
            'draft' => '<p>Mike Mullin, House Speaker, said on Thursday, Dec. 2, that the wall will be built.</p>',
        ];

        $out = app(Rewriter::class)->writeArticle($ai, $mode, $brief);

        $this->assertNotNull($out);
        $this->assertStringContainsString('STRICT FACT RULES', $prompts['system']);
        $this->assertStringContainsString('Never add a first', $prompts['system']);
        $this->assertStringContainsString('CALENDAR (', $prompts['user']);
        if ($mode === 'fix') {
            $this->assertStringContainsString('never replace it with another detail', $prompts['user']);
        }
    }

    public function test_the_rules_name_the_errors_the_fact_check_keeps_finding(): void
    {
        $rules = Rewriter::STRICT_SPECIFICS;

        foreach (['first', 'job title', 'weekday', 'year', 'word for word', 'background knowledge'] as $needle) {
            $this->assertStringContainsString($needle, $rules);
        }
        $this->assertStringStartsWith('STRICT FACT RULES', $rules); // heredoc indentation stripped
    }
}
