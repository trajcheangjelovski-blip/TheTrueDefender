<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Monthly spending limit for the paid OpenAI editor (setting openai_editor_monthly_usd,
 * else PULSE_OPENAI_EDITOR_MONTHLY_USD, default $9 so the bill stays under $10).
 *
 * Spend is kept per calendar month (UTC) in the settings table, from each call's billed
 * tokens at the model's own price. A call goes ahead only if its worst case still fits;
 * when it doesn't, the editor is skipped and articles carry on with the local checks.
 */
final class EditorBudget
{
    public static function limit(): float
    {
        return max(0.0, (float) Setting::get('openai_editor_monthly_usd', config('services.openai.editor_monthly_usd', 9)));
    }

    public static function key(): string
    {
        return 'openai_editor_usd_' . now()->utc()->format('Y-m');
    }

    /** This month's recorded spend, read from the table (not the settings cache). */
    public static function spent(): float
    {
        return (float) (Setting::query()->where('key', self::key())->value('value') ?? 0);
    }

    public static function allows(float $worstCaseUsd): bool
    {
        return self::spent() + $worstCaseUsd <= self::limit();
    }

    /** Worst case for one call: ~3 bytes per input token, the full output cap (reasoning included). Null = price unknown. */
    public static function worstCase(string $model, int $inputBytes, int $maxOutputTokens): ?float
    {
        $price = AiModels::price($model);

        return $price ? (($inputBytes / 3) * $price[0] + $maxOutputTokens * $price[2]) / 1_000_000 : null;
    }

    public static function add(float $usd): void
    {
        if ($usd <= 0) {
            return;
        }
        $write = fn () => Setting::put(self::key(), (string) round(self::spent() + $usd, 5));
        try {
            Cache::lock('openai-editor-budget', 10)->block(10, $write);
        } catch (\Throwable) {
            $write();   // never lose a recorded cost because the lock was busy
        }
    }
}
