<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

/**
 * Every OpenAI editor setting in one place. Admin settings (OpenAI Editor page) win and take effect at
 * once, without a restart; config/.env values are only the fallback. The editor's API key is its own:
 * stored encrypted (openai_editor_key_enc), never shared with the Ollama/AI-engine configuration.
 */
final class EditorSettings
{
    public const MODELS = ['gpt-5.4', 'gpt-5.4-mini', 'gpt-5.5'];

    public const STRATEGIES = [
        'cascade' => 'Every article checked by the first model; the main model gives a second opinion where it is unsure',
        'single' => 'One model (the main model) for everything',
    ];

    /** cascade (default): a cheap first review of every article + a second opinion where needed; or single. */
    public static function strategy(): string
    {
        $s = (string) (self::setting('openai_editor_strategy') ?: config('services.openai.editor_strategy', 'cascade'));

        return array_key_exists($s, self::STRATEGIES) ? $s : 'cascade';
    }

    /** Articles per day to plan the month's budget with; null = measured automatically. */
    public static function expectedArticlesPerDay(): ?float
    {
        $v = (float) self::setting('openai_editor_articles_per_day', 0);

        return $v > 0 ? min(1000.0, $v) : null;
    }

    /** The cascade's first-review model (default gpt-5.4-mini). */
    public static function firstModel(): string
    {
        return (string) (self::setting('openai_editor_first_model') ?: config('services.openai.editor_first_model', 'gpt-5.4-mini'));
    }

    public const PRIORITY_MODES = [
        'auto' => 'Automatic: every article while the budget lasts, priority articles only when it runs short',
        'all' => 'Every article (until the monthly limit)',
        'priority' => 'Priority articles only',
    ];

    public const FALLBACKS = [
        'local' => 'Publish with the local (Ollama) checks only',
        'hold' => 'Hold for manual review',
    ];

    public const KEY_SETTING = 'openai_editor_key_enc';

    public static function enabled(): bool
    {
        return self::bool('openai_editor_enabled', (bool) config('services.openai.editor_enabled', false));
    }

    /** The editor's key: the encrypted admin setting, else PULSE_OPENAI_EDITOR_KEY. Never logged or displayed. */
    public static function key(): ?string
    {
        $stored = (string) self::setting(self::KEY_SETTING, '');
        if ($stored !== '') {
            try {
                $key = trim(Crypt::decryptString($stored));
                if ($key !== '') {
                    return $key;
                }
            } catch (\Throwable) {
                // unreadable (APP_KEY changed): fall back to .env
            }
        }
        $env = trim((string) config('services.openai.editor_key'));

        return $env !== '' ? $env : null;
    }

    public static function keySource(): string
    {
        return filled(self::setting(self::KEY_SETTING)) ? 'admin' : (filled(config('services.openai.editor_key')) ? 'env' : 'none');
    }

    /** "sk-…abcd" — the only form of the key ever shown. */
    public static function maskedKey(): ?string
    {
        $key = self::key();

        return $key ? substr($key, 0, 3) . '…' . substr($key, -4) : null;
    }

    public static function storeKey(?string $key): void
    {
        $key = trim((string) $key);
        Setting::put(self::KEY_SETTING, $key === '' ? null : Crypt::encryptString($key));
    }

    public static function model(): string
    {
        return (string) (self::setting('openai_editor_model') ?: config('services.openai.editor_model', 'gpt-5.4'));
    }

    public static function reasoning(): ?string
    {
        $v = strtolower((string) (self::setting('openai_editor_reasoning') ?: config('services.openai.editor_reasoning', 'low')));

        return in_array($v, ['none', 'low', 'medium', 'high'], true) ? $v : null;
    }

    /** Reasoning for the cascade's first check: none (cheapest), low (default) or medium. */
    public static function firstReasoning(): string
    {
        $v = strtolower((string) (self::setting('openai_editor_first_reasoning') ?: 'low'));

        return in_array($v, ['none', 'low', 'medium'], true) ? $v : 'low';
    }

    public static function maxTokens(): int
    {
        return max(500, (int) (self::setting('openai_editor_max_tokens') ?: config('services.openai.editor_max_tokens', 3000)));
    }

    public static function flex(): bool
    {
        return self::bool('openai_editor_flex', (bool) config('services.openai.editor_flex', false));
    }

    public static function monthlyLimit(): float
    {
        return max(0.0, (float) self::setting('openai_editor_monthly_usd', config('services.openai.editor_monthly_usd', 9)));
    }

    public static function researchEnabled(): bool
    {
        return self::bool('openai_editor_research', (bool) config('services.openai.editor_research', false));
    }

    /** Additional SearXNG searches per article (0–2). */
    public static function maxSearches(): int
    {
        return max(0, min(2, (int) self::setting('openai_editor_max_searches', 2)));
    }

    /** OpenAI calls per article attempt (1–2): the second is the review after research. */
    public static function maxCalls(): int
    {
        return max(1, min(2, (int) self::setting('openai_editor_max_calls', 2)));
    }

    public static function priorityMode(): string
    {
        $m = (string) self::setting('openai_editor_priority_mode', 'all');

        return array_key_exists($m, self::PRIORITY_MODES) ? $m : 'all';
    }

    /** What happens when OpenAI cannot review an article before it raised any concern: 'local' (default) or 'hold'. */
    public static function fallback(): string
    {
        $f = (string) self::setting('openai_editor_fallback', 'local');

        return array_key_exists($f, self::FALLBACKS) ? $f : 'local';
    }

    public static function improvements(): bool
    {
        return self::bool('openai_editor_improvements', true);
    }

    /**
     * May the editor stop a story the local check passed (send it back for a rewrite, or hold it)? Off by default
     * (17 Dec 2026): off, it only improves stories, and anything it could not settle is recorded for an editor.
     */
    public static function canBlock(): bool
    {
        return self::bool('openai_editor_can_block', false);
    }

    /**
     * Run a full local (Ollama) fact-check again on an OpenAI-corrected draft? Off by default (17 Dec 2026): it
     * took 3-8 minutes per story, and each correction is already proven by a source quote in code.
     */
    public static function localRecheck(): bool
    {
        return self::bool('openai_editor_local_recheck', false);
    }

    public static function detailedLog(): bool
    {
        return self::bool('openai_editor_detailed_log', false);
    }

    /** Minutes to stop calling OpenAI after a failed call (rate limit, outage, timeout, bad key). */
    public static function cooldownMinutes(): int
    {
        return max(1, min(1440, (int) self::setting('openai_editor_cooldown_minutes', 15)));
    }

    /** Per-run overrides (preview command only); never persisted. */
    public static array $override = [];

    private static function setting(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, self::$override) ? self::$override[$key] : Setting::get($key, $default);
    }

    private static function bool(string $key, bool $default): bool
    {
        $v = self::setting($key);

        return $v === null ? $default : filter_var($v, FILTER_VALIDATE_BOOL);
    }
}
