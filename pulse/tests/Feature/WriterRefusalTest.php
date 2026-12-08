<?php

namespace Tests\Feature;

use App\Services\AiClient;
use App\Services\Rewriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 8 Dec 2026: 15 of 83 runs ended "the writer produced nothing usable". On trusted-outlet stories the writer was
 * told to answer "needs_reporting" when it could not reach the word floor, but the pipeline may not accept that
 * answer there, so it was thrown away and the story retried. Now the writer is not offered a refusal it cannot use.
 */
class WriterRefusalTest extends TestCase
{
    use RefreshDatabase;

    private function brief(bool $allow): array
    {
        return ['title' => 'Mamdani demands steeper taxes', 'category' => 'Politics', 'allow_needs_reporting' => $allow, 'min_words' => 500,
            'sources' => [['name' => 'NY Post', 'url' => 'https://nypost.com/a', 'text' => str_repeat('Mayor Zohran Mamdani called for higher taxes on top earners. ', 40)]]];
    }

    /** @return array{0: AiClient, 1: \ArrayObject} the fake AI and what it was sent */
    private function ai(array $answer): array
    {
        $seen = new \ArrayObject;
        $ai = \Mockery::mock(AiClient::class)->makePartial();
        $ai->shouldReceive('json')->andReturnUsing(function ($stage, $system, $user, $props) use ($answer, $seen) {
            $seen['enum'] = $props['status']['enum'];
            $seen['system'] = $system;
            $seen['user'] = $user;

            return $answer;
        });

        return [$ai, $seen];
    }

    public function test_a_trusted_story_is_not_offered_a_refusal_and_gets_a_draft(): void
    {
        $body = '<p>' . str_repeat('Mayor Zohran Mamdani called for higher taxes on top earners, the New York Post reported. ', 20) . '</p>';
        [$ai, $seen] = $this->ai(['status' => 'ready', 'headline' => 'H', 'excerpt' => 'E.', 'story_type' => 'political', 'meta_title' => 'M', 'meta_description' => 'D', 'body' => $body, 'reporting_gaps' => ['budget figures']]);

        $draft = app(Rewriter::class)->writeArticle($ai, 'new', $this->brief(false));

        $this->assertSame(['ready'], $seen['enum'], 'no needs_reporting option where the caller cannot accept it');
        $this->assertStringContainsString('shorter is fine', $seen['user']);
        $this->assertStringNotContainsString('return status "needs_reporting"', $seen['user']);
        $this->assertNotNull($draft);
        $this->assertNull(Rewriter::$lastReject);
    }

    public function test_an_untrusted_story_may_still_answer_needs_reporting(): void
    {
        [$ai, $seen] = $this->ai(['status' => 'needs_reporting', 'body' => '', 'reporting_gaps' => ['second source']]);

        $draft = app(Rewriter::class)->writeArticle($ai, 'new', $this->brief(true));

        $this->assertSame(['ready', 'needs_reporting'], $seen['enum']);
        $this->assertTrue($draft['needs_reporting'] ?? false);
    }

    public function test_the_reason_for_an_unusable_answer_is_recorded(): void
    {
        [$ai] = $this->ai(['status' => 'ready', 'headline' => 'H', 'excerpt' => 'E.', 'body' => '<p>Too short.</p>']);
        $this->assertNull(app(Rewriter::class)->writeArticle($ai, 'new', $this->brief(false)));
        $this->assertStringContainsString('words (minimum 200)', (string) Rewriter::$lastReject);
    }
}
