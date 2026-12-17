<?php

namespace App\Support;

use App\Models\EditorLedgerEntry;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * The OpenAI editor's monthly spending limit (default $9, OpenAI Editor settings), kept in a ledger.
 *
 * Before every call its worst case is RESERVED under a lock, and the call goes ahead only if this month's
 * charges plus all open reservations plus that worst case still fit the limit, so concurrent workers can
 * never overshoot it. After the call the reservation is settled at the billed cost (Flex at half price).
 * A call that got no response (timeout, dropped connection) is charged its full reservation, because it
 * may have been billed; a refused request (HTTP error) is released. A reservation left open by a process
 * that died is counted as spent after 30 minutes. The limit is never raised automatically.
 */
final class EditorBudget
{
    private const STALE_MINUTES = 30;

    public static function limit(): float
    {
        return EditorSettings::monthlyLimit();
    }

    public static function month(): string
    {
        return now()->utc()->format('Y-m');
    }

    /** Spend recorded by the first editor version (single counter); still counted for its month. */
    public static function key(): string
    {
        return 'openai_editor_usd_' . self::month();
    }

    /** This month's committed spend: charges + open reservations (+ the first version's counter). */
    public static function spent(): float
    {
        $m = self::month();

        // One snapshot: a concurrent settlement must not fall between two separate sums.
        $legacy = (float) (Setting::query()->where('key', self::key())->value('value') ?? 0);
        $committed = EditorLedgerEntry::query()->where('month', $m)
            ->selectRaw("SUM(CASE WHEN status = 'charged' THEN charged_usd WHEN status = 'reserved' THEN reserved_usd ELSE 0 END) AS committed")
            ->first()->committed;

        return round((float) $committed + $legacy, 5);
    }

    /** Settled charges only. */
    public static function charged(): float
    {
        $m = self::month();
        $legacy = (float) (Setting::query()->where('key', self::key())->value('value') ?? 0);

        return round((float) EditorLedgerEntry::query()->where('month', $m)->where('status', 'charged')->sum('charged_usd') + $legacy, 5);
    }

    public static function remaining(): float
    {
        return max(0.0, round(self::limit() - self::spent(), 5));
    }

    public static function allows(float $worstCaseUsd): bool
    {
        return self::spent() + $worstCaseUsd <= self::limit();
    }

    /** Worst case for one call: one token per input byte plus framing allowance, the full output cap (reasoning included). Null = price unknown. */
    public static function worstCase(string $model, int $inputBytes, int $maxOutputTokens): ?float
    {
        $price = AiModels::price($model);

        return $price ? ceil((($inputBytes + 1024) * $price[0] + $maxOutputTokens * $price[2]) / 10) / 100_000 : null;
    }

    /** Reserve $usd for one call. Returns the ledger id, or null when it does not fit (or the lock is busy). */
    public static function reserve(float $usd, ?int $postId, string $stage, string $model): ?int
    {
        return self::locked(function () use ($usd, $postId, $stage, $model) {
            self::expireStale();
            if (self::spent() + $usd > self::limit()) {
                return null;
            }

            return EditorLedgerEntry::create([
                'month' => self::month(), 'post_id' => $postId, 'stage' => $stage, 'status' => 'reserved',
                'model' => $model, 'reserved_usd' => round($usd, 5),
            ])->id;
        });
    }

    /** The call was answered: charge what it cost. */
    public static function settle(int $id, float $usd, int $promptTokens = 0, int $completionTokens = 0, ?string $model = null): void
    {
        EditorLedgerEntry::query()->whereKey($id)->update(array_filter([
            'status' => 'charged', 'charged_usd' => ceil(max(0.0, $usd) * 100_000) / 100_000,
            'prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'model' => $model,
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
    }

    /** No response (timeout, connection lost): it may have been billed, so charge the whole reservation. */
    public static function settleAtReservation(int $id, string $note): void
    {
        EditorLedgerEntry::query()->whereKey($id)->where('status', 'reserved')
            ->update(['status' => 'charged', 'charged_usd' => \Illuminate\Support\Facades\DB::raw('reserved_usd'), 'note' => mb_substr($note, 0, 250), 'updated_at' => now()]);
    }

    /** Refused before any work (HTTP error, call not made): nothing is charged. */
    public static function release(int $id, string $note): void
    {
        EditorLedgerEntry::query()->whereKey($id)->where('status', 'reserved')
            ->update(['status' => 'released', 'note' => mb_substr($note, 0, 250), 'updated_at' => now()]);
    }

    /** Record a cost directly (kept for callers of the first version). */
    public static function add(float $usd): void
    {
        if ($usd > 0) {
            EditorLedgerEntry::create(['month' => self::month(), 'stage' => 'review', 'status' => 'charged', 'charged_usd' => round($usd, 5)]);
        }
    }

    private static function expireStale(): void
    {
        EditorLedgerEntry::query()->where('status', 'reserved')->where('created_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'charged', 'charged_usd' => \Illuminate\Support\Facades\DB::raw('reserved_usd'), 'note' => 'reservation never settled (process stopped)', 'updated_at' => now()]);
    }

    private static function locked(callable $fn): mixed
    {
        try {
            return Cache::lock('openai-editor-budget', 15)->block(10, $fn);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return null;   // could not reserve safely: no call
        }
    }
}
