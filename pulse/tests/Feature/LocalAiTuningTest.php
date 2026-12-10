<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\AiEndpoint;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 10 Dec 2026: the site's AI runs on the owner's desktop (Ollama, Qwen 3.5 35B-A3B). Its model file carries Qwen's
 * chat defaults (temperature 0.7, presence_penalty 1.5) and every call ran without thinking. local_ai_tuning (off by
 * default) adds news sampling, and thinking for the checking stages only. OpenAI requests are never touched.
 */
class LocalAiTuningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        AiEndpoint::$tuningOverride = null;
        parent::tearDown();
    }

    /** The request body as the AI server would receive it. */
    private function sent(array $body, string $base = 'http://localhost:11434/v1'): array
    {
        Setting::put('ai_base_url', $base);
        $captured = null;
        $handler = AiEndpoint::middleware()(function ($request) use (&$captured) {
            $captured = json_decode((string) $request->getBody(), true);

            return new FulfilledPromise(new Response(200));
        });
        $handler(new Request('POST', $base . '/chat/completions', ['Content-Type' => 'application/json'], json_encode($body)), []);

        return $captured ?? $body; // an untouched OpenAI request passes through as it was
    }

    private function writer(): array
    {
        return ['model' => 'gpt-5.4-mini', 'messages' => [], 'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'article_write']]];
    }

    private function checker(): array
    {
        return ['model' => 'gpt-5.4', 'reasoning_effort' => 'medium', 'messages' => [], 'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'fact_check']]];
    }

    public function test_off_by_default_nothing_changes_for_the_local_model(): void
    {
        $w = $this->sent($this->writer());
        $c = $this->sent($this->checker());
        $this->assertSame('none', $w['reasoning_effort']);
        $this->assertSame('none', $c['reasoning_effort'], 'no thinking while tuning is off');
        $this->assertArrayNotHasKey('temperature', $w);
        $this->assertArrayNotHasKey('presence_penalty', $c);
    }

    public function test_tuning_thinks_only_on_checks_and_samples_for_news(): void
    {
        Setting::put('local_ai_tuning', '1');
        $w = $this->sent($this->writer());
        $c = $this->sent($this->checker());

        $this->assertSame('none', $w['reasoning_effort'], 'the writer does not think');
        $this->assertSame('medium', $c['reasoning_effort'], 'the fact-check thinks');
        $this->assertEquals(0.2, $c['temperature']);
        $this->assertEquals(0, $c['presence_penalty']);
        $this->assertEquals(0.5, $w['temperature']);
        $this->assertLessThan(1.5, $w['presence_penalty']);
        $this->assertNotSame('gpt-5.4', $c['model'], 'OpenAI model names still map to the local model');
    }

    public function test_a_value_the_caller_set_is_kept(): void
    {
        AiEndpoint::$tuningOverride = true;
        $w = $this->sent($this->writer() + ['temperature' => 0.9]);
        $this->assertEquals(0.9, $w['temperature']);
    }

    public function test_openai_requests_are_never_tuned(): void
    {
        AiEndpoint::$tuningOverride = true;
        $c = $this->sent($this->checker(), AiEndpoint::OPENAI);
        $this->assertSame('gpt-5.4', $c['model']);
        $this->assertSame('medium', $c['reasoning_effort']);
        $this->assertArrayNotHasKey('temperature', $c);
    }

    public function test_the_preview_override_wins_over_the_setting(): void
    {
        Setting::put('local_ai_tuning', '1');
        AiEndpoint::$tuningOverride = false;
        $this->assertFalse(AiEndpoint::tuning());
        $this->assertSame([], AiEndpoint::sampling(true));
    }
}
