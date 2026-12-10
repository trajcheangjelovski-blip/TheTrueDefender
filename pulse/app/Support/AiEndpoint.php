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

    /**
     * The AI server in use: the primary one (setting ai_primary_url, e.g. a GPU PC
     * over Tailscale) while it answers and has the site's model, otherwise the
     * normal AI server URL (the local Ollama on this host). Checked once a minute.
     */
    public static function base(): string
    {
        $primary = self::primary();
        if ($primary !== null && self::primaryUp($primary)) {
            return $primary;
        }

        return self::fallback();
    }

    /** The normal AI server (setting ai_base_url) — the fallback when the primary is off. */
    public static function fallback(): string
    {
        $url = trim((string) (Setting::get('ai_base_url') ?: config('services.openai.base_url', self::OPENAI)));

        return rtrim($url !== '' ? $url : self::OPENAI, '/');
    }

    public static function primary(): ?string
    {
        $url = trim((string) Setting::get('ai_primary_url'));

        return $url !== '' ? rtrim($url, '/') : null;
    }

    /**
     * Is the primary Ollama reachable and does it have the site's model? Plain curl
     * (not the Http client) so the AI middleware is not re-entered. Cached 60 s.
     */
    public static function primaryUp(string $url): bool
    {
        return (bool) \Illuminate\Support\Facades\Cache::remember('ai-primary-up:' . md5($url), 60, function () use ($url) {
            $root = preg_replace('#/v1$#', '', $url);
            $ch = curl_init($root . '/api/tags');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || ! is_string($body)) {
                return false;
            }
            $want = self::localModel();
            foreach ((array) (json_decode($body, true)['models'] ?? []) as $m) {
                $name = (string) ($m['name'] ?? '');
                if ($name === $want || $name === $want . ':latest') {
                    return true;
                }
            }

            return false;
        });
    }

    /** Tuning for THIS process only (posts:preview-writing --tuning=on|off); null = the setting. */
    public static ?bool $tuningOverride = null;

    /**
     * News tuning for a local model (setting local_ai_tuning, off by default). When on: thinking for the checking
     * stages only (research, fact-check, headline check), and news sampling instead of the model file's chat defaults.
     */
    public static function tuning(): bool
    {
        return self::$tuningOverride ?? (bool) (int) Setting::get('local_ai_tuning', '0');
    }

    /**
     * Sampling for one local call, or [] to keep the model file's values. The Qwen chat defaults (temperature 0.7,
     * presence_penalty 1.5) push the model away from words it has just used — but a news article must repeat names,
     * numbers and quotes exactly (10 Dec 2026). Checking runs cooler than writing; a little penalty on writing
     * guards against loops.
     */
    public static function sampling(bool $checking): array
    {
        if (! self::tuning()) {
            return [];
        }

        return $checking
            ? ['temperature' => 0.2, 'top_p' => 0.9, 'presence_penalty' => 0.0, 'frequency_penalty' => 0.0]
            : ['temperature' => 0.5, 'top_p' => 0.9, 'presence_penalty' => 0.2, 'frequency_penalty' => 0.0];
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
                    if (str_ends_with($path, '/chat/completions')) {
                        // Research, fact-check and headline check ask for reasoning; the writer does not.
                        $checking = isset($body['reasoning_effort']) && $body['reasoning_effort'] !== 'none';
                        if (! Setting::get('local_ai_thinking') && ! ($checking && self::tuning())) {
                            $body['reasoning_effort'] = 'none';
                        }
                        $body += self::sampling($checking);   // += never overrides a value the caller set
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
