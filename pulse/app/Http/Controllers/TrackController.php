<?php

namespace App\Http\Controllers;

use App\Models\ClickEvent;
use App\Models\NativeAdStat;
use App\Models\NativeCreative;
use App\Models\Post;
use App\Models\StatDaily;
use App\Models\Visit;
use App\Support\BotDetector;
use Illuminate\Http\Request;

class TrackController extends Controller
{
    /**
     * Presence heartbeat — a reader's tab pings this while open so the admin
     * dashboard can show real-time active visitors. Anonymous: keyed only on a
     * first-party id the browser generates and keeps in localStorage.
     */
    public function heartbeat(Request $request)
    {
        // Bots don't count as active readers — drop the ping before it hits Visit.
        if (BotDetector::isBot($request)) {
            return response()->noContent();
        }

        $visitorId = (string) $request->input('vid', '');
        if ($visitorId === '' || strlen($visitorId) > 40) {
            return response()->noContent();
        }

        $device = (string) $request->input('device', '');
        $path = (string) $request->input('path', '');

        $visit = Visit::firstOrNew(['visitor_id' => $visitorId]);
        if (! $visit->exists) {
            $visit->created_at = now();
        }
        $visit->path = $path !== '' ? mb_substr($path, 0, 255) : null;
        $visit->device = in_array($device, ['mobile', 'tablet', 'desktop'], true) ? $device : null;
        $visit->country = $this->country($request);
        $visit->user_agent = mb_substr((string) $request->userAgent(), 0, 255) ?: null;
        $visit->last_seen_at = now();
        $visit->save();

        // Keep the table bounded: occasionally drop rows untouched for a week.
        if (random_int(1, 100) === 1) {
            Visit::where('last_seen_at', '<', now()->subDays(7))->delete();
        }

        return response()->noContent();
    }

    /** A headline was clicked from a list — record a click for hook CTR. */
    public function click(Request $request)
    {
        if (BotDetector::isBot($request)) {
            return response()->noContent();
        }

        $slug = (string) $request->input('slug', '');
        if ($slug !== '') {
            $post = Post::where('slug', $slug)->where('status', 'published')->first();
            if ($post) {
                $post->increment('clicks');
                StatDaily::bump('clicks');

                $vid = (string) $request->input('vid', '');
                ClickEvent::create([
                    'post_id' => $post->id,
                    'visitor_id' => ($vid !== '' && strlen($vid) <= 40) ? $vid : null,
                    'country' => $this->country($request),
                    'created_at' => now(),
                ]);
            }
        }

        return response()->noContent();
    }

    /** Visitor country (ISO alpha-2) from Cloudflare's CF-IPCountry header. */
    private function country(Request $request): ?string
    {
        $cc = strtoupper((string) $request->header('CF-IPCountry', ''));

        // Cloudflare uses XX/T1 for unknown/Tor; keep only real 2-letter codes.
        return (strlen($cc) === 2 && ctype_alpha($cc) && $cc !== 'XX' && $cc !== 'T1') ? $cc : null;
    }

    /** Headlines that scrolled into view — record impressions (one per unique slug). */
    public function impressions(Request $request)
    {
        if (BotDetector::isBot($request)) {
            return response()->noContent();
        }

        $slugs = collect((array) $request->input('slugs', []))
            ->map(fn ($s) => (string) $s)->filter()->unique()->take(60)->values()->all();

        if (! empty($slugs)) {
            $affected = Post::whereIn('slug', $slugs)->where('status', 'published')->increment('impressions');
            StatDaily::bump('impressions', (int) $affected);
        }

        return response()->noContent();
    }

    /** First-party native ad scrolled into view — one impression per creative+placement. */
    public function nativeImpressions(Request $request)
    {
        if (BotDetector::isBot($request)) {
            return response()->noContent();
        }

        $items = collect((array) $request->input('items', []))
            ->map(fn ($i) => [
                'c' => (int) ($i['c'] ?? 0),
                'p' => mb_substr((string) ($i['p'] ?? ''), 0, 64),
            ])
            ->filter(fn ($i) => $i['c'] > 0 && $i['p'] !== '')
            ->unique(fn ($i) => $i['c'] . '|' . $i['p'])
            ->take(30);

        foreach ($items as $i) {
            $this->bumpNative($i['c'], $i['p'], 'impressions');
        }

        return response()->noContent();
    }

    /** First-party native ad clicked — record a click for creative + placement CTR. */
    public function nativeClick(Request $request)
    {
        if (BotDetector::isBot($request)) {
            return response()->noContent();
        }

        $id = (int) $request->input('c', 0);
        $placement = mb_substr((string) $request->input('p', ''), 0, 64);
        if ($id > 0 && $placement !== '') {
            $this->bumpNative($id, $placement, 'clicks');
        }

        return response()->noContent();
    }

    /** Increment a counter on the creative total and its per-placement stat row. */
    private function bumpNative(int $creativeId, string $placement, string $column): void
    {
        $creative = NativeCreative::find($creativeId);
        if (! $creative) {
            return;
        }

        $creative->increment($column);

        $stat = NativeAdStat::firstOrCreate(
            ['creative_id' => $creativeId, 'placement' => $placement],
            ['impressions' => 0, 'clicks' => 0],
        );
        $stat->increment($column);
    }
}
