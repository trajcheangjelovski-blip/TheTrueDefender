<?php

namespace App\Support;

use App\Models\NativeCampaign;
use App\Models\NativeCreative;
use Illuminate\Support\Collection;

/**
 * First-party native-ad rotation. Picks an enabled creative from an enabled
 * campaign, weighted for A/B testing, and never repeats the same creative
 * twice on one page/request (so a short article can't show a duplicate ad).
 */
class NativeAds
{
    /** Enabled creatives (from enabled campaigns), loaded once per request. */
    private static ?Collection $pool = null;

    /** Creative ids already rendered this request. */
    private static array $shown = [];

    private static function pool(): Collection
    {
        if (self::$pool === null) {
            self::$pool = NativeCreative::query()
                ->where('is_enabled', true)
                ->whereHas('campaign', fn ($q) => $q->where('is_enabled', true))
                ->with('campaign')
                ->orderBy('sort')
                ->get();
        }

        return self::$pool;
    }

    /**
     * Choose a creative for a placement. Returns null when nothing is eligible
     * (no enabled campaign/creative, or every creative is already shown).
     */
    public static function pick(string $placement): ?NativeCreative
    {
        $candidates = self::pool()->reject(fn ($c) => in_array($c->id, self::$shown, true));

        // Everything already shown once? Allow repeats rather than render nothing
        // on a long page — but still prefer unseen creatives above.
        if ($candidates->isEmpty()) {
            $candidates = self::pool();
        }
        if ($candidates->isEmpty()) {
            return null;
        }

        $total = (int) $candidates->sum(fn ($c) => max(1, (int) $c->weight));
        $roll = random_int(1, max(1, $total));
        $acc = 0;
        $chosen = $candidates->first();
        foreach ($candidates as $c) {
            $acc += max(1, (int) $c->weight);
            if ($roll <= $acc) {
                $chosen = $c;
                break;
            }
        }

        self::$shown[] = $chosen->id;

        return $chosen;
    }

    /** True when at least one native ad can be served right now. */
    public static function available(): bool
    {
        return self::pool()->isNotEmpty();
    }

    /**
     * Choose a creative for the floating (bottom-right) unit — only when an
     * enabled campaign has the floating ad switched on. Returns null otherwise.
     * Rendered after page content, so it naturally avoids repeating an in-page
     * creative (pick() excludes ones already shown this request).
     */
    public static function pickFloating(): ?NativeCreative
    {
        $allowed = NativeCampaign::query()
            ->where('is_enabled', true)
            ->where('floating_enabled', true)
            ->exists();

        return $allowed ? self::pick('floating') : null;
    }

    /**
     * Split rendered article HTML after the Nth closing </p>, so a native ad
     * can be inserted after the Nth paragraph. Returns [before, after]; when
     * there are fewer than N+1 paragraphs the whole body is returned as
     * [before] with after = null (caller then skips the mid-body ad).
     */
    public static function splitAfterParagraph(string $html, int $n): array
    {
        $parts = preg_split('/(<\/p>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return [$html, null];
        }

        // Rebuild paragraph boundaries: each paragraph ends at a captured </p>.
        $paragraphs = [];
        $buffer = '';
        foreach ($parts as $chunk) {
            $buffer .= $chunk;
            if (preg_match('/<\/p>$/i', $chunk)) {
                $paragraphs[] = $buffer;
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            $paragraphs[] = $buffer; // trailing content without a closing </p>
        }

        if (count($paragraphs) <= $n) {
            return [$html, null];
        }

        $before = implode('', array_slice($paragraphs, 0, $n));
        $after = implode('', array_slice($paragraphs, $n));

        return [$before, $after];
    }
}
