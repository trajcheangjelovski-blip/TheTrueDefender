<?php

namespace App\Support;

use App\Models\Setting;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * Where the site's AI calls go.
 *
 * Default: OpenAI. Set "AI server URL" (setting ai_base_url, or PULSE_AI_BASE_URL)
 * to any OpenAI-compatible server — e.g. the local Ollama on this host,
 * http://host.docker.internal:11434/v1 — and every chat, embedding and model-list
 * call goes there instead, with the same prompts and JSON schemas.
 *
 * For a local server (anything that is not api.openai.com):
 *  - no API key is needed (a placeholder token is sent);
 *  - OpenAI model names (gpt-*, text-embedding-*) are mapped to the local models;
 *  - "thinking" is switched off (reasoning_effort "none") unless local_ai_thinking
 *    is on — on a CPU a thinking model spends minutes per call;
 *  - HTTP and PHP time limits are raised (CPU inference is slow);
 *  - image generation is skipped, so source photos are used instead.
 */
final class AiEndpoint
{
    public const OPENAI = 'https://api.openai.com/v1';

    public static function base(): string
    {
        $url = trim((string) (Setting::get('ai_base_url') ?: config('services.openai.base_url', self::OPENAI)));

        return rtrim($url !== '' ? $url : self::OPENAI, '/');
    }

    public static function url(string $path): string
    {
        return self::base() . '/' . ltrim($path, '/');
    }

    public static function isLocal(): bool
    {
        return ! str_contains(self::base(), 'api.openai.com');
    }

    /** The bearer token: the OpenAI key if set, a placeholder for a local server, otherwise null (AI off). */
    public static function key(): ?string
    {
        $key = Setting::get('openai_key', config('services.openai.key'));
        if (filled($key)) {
            return (string) $key;
        }

        return self::isLocal() ? 'local' : null;
    }

    public static function localModel(): string
    {
        return (string) (Setting::get('local_ai_model') ?: config('services.openai.local_model', 'qwen3.5:9b-q8_0'));
    }

    public static function embeddingModel(): string
    {
        if (! self::isLocal()) {
            return 'text-embedding-3-small';
        }

        return (string) (Setting::get('local_embedding_model') ?: config('services.openai.local_embedding_model', 'qwen3-embedding:0.6b'));
    }

    /** Seconds one local AI call may take (prompt reading + writing on CPU). */
    public static function localTimeout(): int
    {
        return max(60, (int) (Setting::get('local_ai_timeout') ?: config('services.openai.local_timeout', 1800)));
    }

    /** set_time_limit() for AI calls: on a local server the PHP limit must outlast the long HTTP timeout. */
    public static function timeLimit(int $seconds): void
    {
        set_time_limit(self::isLocal() ? self::localTimeout() + 60 : $seconds);
    }

    /**
     * Guzzle middleware (registered globally in AppServiceProvider). It only touches
     * requests to a local AI server; OpenAI requests pass through unchanged.
     */
    public static function middleware(): callable
    {
        return static function (callable $handler): callable {
            return static function (RequestInterface $request, array $options) use ($handler) {
                if (! self::isLocal() || ! str_starts_with((string) $request->getUri(), self::base())) {
                    return $handler($request, $options);
                }

                $options['timeout'] = self::localTimeout();
                $path = $request->getUri()->getPath();
                $body = json_decode((string) $request->getBody(), true);

                if (is_array($body)) {
                    $model = (string) ($body['model'] ?? '');
                    if (array_key_exists('model', $body) && ($model === '' || preg_match('/^(gpt-|o\d|chatgpt-|text-embedding-|dall-e|gpt-image)/i', $model))) {
                        $body['model'] = str_ends_with($path, '/embeddings') ? self::embeddingModel() : self::localModel();
                    }
                    if (str_ends_with($path, '/chat/completions') && ! Setting::get('local_ai_thinking')) {
                        $body['reasoning_effort'] = 'none';
                    }
                    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $request = $request->withBody(Utils::streamFor($json))
                        ->withHeader('Content-Length', (string) strlen($json));
                }

                return $handler($request, $options);
            };
        };
    }
}
