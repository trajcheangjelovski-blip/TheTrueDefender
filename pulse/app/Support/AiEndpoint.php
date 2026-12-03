<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Where AI text calls go: OpenAI by default, or any OpenAI-compatible server
 * (Ollama, llama.cpp, vLLM — e.g. the self-hosted Llama model) when
 * AI_BASE_URL / the "ai_base_url" setting points elsewhere.
 *
 * Image generation stays on OpenAI (a Llama text model cannot draw); it runs
 * only while an OpenAI key is still configured.
 */
class AiEndpoint
{
    public const OPENAI = 'https://api.openai.com/v1';

    /** Base URL ending in /v1, without a trailing slash. */
    public static function baseUrl(): string
    {
        $url = (string) (Setting::get('ai_base_url') ?: config('services.openai.base_url') ?: self::OPENAI);

        return rtrim(trim($url), '/');
    }

    public static function url(string $path): string
    {
        return self::baseUrl() . '/' . ltrim($path, '/');
    }

    public static function isOpenAi(): bool
    {
        return parse_url(self::baseUrl(), PHP_URL_HOST) === 'api.openai.com';
    }

    /** The OpenAI key (Admin setting, then OPENAI_API_KEY). */
    public static function openAiKey(): ?string
    {
        $key = Setting::get('openai_key', config('services.openai.key'));

        return filled($key) ? trim((string) $key) : null;
    }

    /**
     * Bearer token for text calls. For a self-hosted server we never send the
     * OpenAI key; we send AI_API_KEY (or the "ai_api_key" setting), or a
     * placeholder when the server needs no key — so AI stays enabled.
     */
    public static function key(): ?string
    {
        if (self::isOpenAi()) {
            return self::openAiKey();
        }
        $key = Setting::get('ai_api_key') ?: config('services.openai.server_key');

        return filled($key) ? trim((string) $key) : 'no-key';
    }

    public static function enabled(): bool
    {
        return filled(self::key());
    }

    public static function embeddingModel(): string
    {
        return (string) (Setting::get('ai_embedding_model') ?: config('services.openai.embedding_model', 'text-embedding-3-small'));
    }

    /**
     * HTTP timeout for an AI call: the caller's own value, raised to AI_MIN_TIMEOUT
     * (seconds) when set. A CPU-only Llama server needs minutes per article.
     */
    public static function timeout(int $seconds): int
    {
        return max($seconds, (int) config('services.openai.min_timeout', 0));
    }
}
