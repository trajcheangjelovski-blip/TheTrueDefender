<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AiClient;
use App\Support\AiEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Text AI calls can go to a self-hosted OpenAI-compatible server (e.g. Llama on Ollama). */
class AiEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeReply(): array
    {
        return ['choices' => [['message' => ['content' => json_encode(['ok' => true])], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]];
    }

    public function test_defaults_to_openai(): void
    {
        Setting::put('openai_key', 'sk-test');
        $this->assertTrue(AiEndpoint::isOpenAi());
        $this->assertSame('https://api.openai.com/v1/chat/completions', AiEndpoint::url('chat/completions'));
        $this->assertSame('sk-test', AiEndpoint::key());
    }

    public function test_self_hosted_server_gets_calls_without_the_openai_key_or_reasoning_effort(): void
    {
        config(['services.openai.base_url' => 'http://10.0.0.2:11434/v1/']);
        Setting::put('openai_key', 'sk-secret');
        Setting::put('openai_model', 'llama-b9');

        $sent = null;
        Http::fake(['10.0.0.2:11434/*' => function ($request) use (&$sent) {
            $sent = $request;

            return Http::response($this->fakeReply());
        }]);

        $ai = new AiClient;
        $this->assertTrue($ai->enabled());   // no key needed for the self-hosted server
        $out = $ai->json('probe', 'sys', 'user', ['ok' => ['type' => 'boolean']], null, 30, 'medium');

        $this->assertSame(['ok' => true], $out);
        $this->assertSame('http://10.0.0.2:11434/v1/chat/completions', $sent->url());
        $this->assertSame('llama-b9', $sent['model']);
        $this->assertArrayNotHasKey('reasoning_effort', $sent->data());
        $this->assertStringNotContainsString('sk-secret', $sent->header('Authorization')[0] ?? '');
    }

    public function test_self_hosted_server_key_and_min_timeout(): void
    {
        config(['services.openai.base_url' => 'http://10.0.0.2:8000/v1', 'services.openai.server_key' => 'srv-key', 'services.openai.min_timeout' => 600]);
        $this->assertSame('srv-key', AiEndpoint::key());
        $this->assertSame(600, AiEndpoint::timeout(30));
        $this->assertSame(900, AiEndpoint::timeout(900));
    }
}
