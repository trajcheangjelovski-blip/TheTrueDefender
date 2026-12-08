<?php

namespace App\Support;

use App\Models\Post;
use App\Models\Setting;
use App\Services\Deduplicator;
use Illuminate\Support\Str;

/**
 * One event, one article. Decides whether another live or ready story already
 * covers this story's event AND its latest development.
 *
 * The event key (date|place|type) is written by the AI as free text ("Kingfield
 * neighborhood, Minneapolis" vs "South Minneapolis, outside Chief Bell's home";
 * "Law enforcement shooting" vs "Police Shooting"), so an exact key match misses
 * most repeats of the same event. 8 Dec 2026, #126/#140: two articles on the same
 * DHS statement about the same killing went live because the keys differed.
 *
 * Same event   = same event key, OR event dates at most a day apart and the
 *                events' descriptions mean the same thing (embedding cosine
 *                >= same_event_similarity, default 0.80).
 * New update   = our latest development is dated later AND describes something
 *                different (cosine < same_development_similarity, default 0.75).
 *                A later date alone (a later article about the same statement)
 *                is not a new development.
 *
 * Measured on 68 stories of 1-8 Dec 2026: repeats of one event scored 0.85-0.98,
 * different events with shared people/places at most 0.64; repeats of one
 * development 0.79-0.88, genuinely different developments 0.50-0.69.
 * Without the embedding service it falls back to the exact key and dates.
 */
class SameEvent
{
    /** @return array{post: Post, reason: string}|null */
    public static function covering(Post $post, array $package): ?array
    {
        $hit = self::find($post, $package, fn ($q) => $q->where(fn ($q) => $q->where('status', 'published')
            ->orWhere(fn ($q) => $q->where('status', 'draft')->where('review_status', 'ready'))));

        return $hit ? ['post' => $hit, 'reason' => "Same event already covered by #{$hit->id} (\"" . Str::limit($hit->title, 60)
            . '") with no newer development.'] : null;
    }

    /**
     * An EARLIER story about the same event (last 24 h) already failed the fact-check, and this one brings no
     * newer development: another full run would most likely fail the same way (8 Dec: #158 -> #165 Hegseth memo,
     * #163 -> #164 Ocasio-Cortez, 40 minutes of AI time in one hour). The earlier story keeps its own retries.
     *
     * @return array{post: Post, reason: string}|null
     */
    public static function alreadyFailed(Post $post, array $package): ?array
    {
        if (! (bool) (int) Setting::get('skip_failed_event_repeats', '1')) {
            return null;
        }
        $hit = self::find($post, $package, fn ($q) => $q->where('status', 'draft')
            ->whereIn('review_status', ['needs_rewrite', 'needs_research', 'manual_review'])
            ->whereNotNull('fact_check')->where('created_at', '>=', now()->subDay())
            ->when($post->id, fn ($q) => $q->where('id', '<', $post->id)));

        return $hit ? ['post' => $hit, 'reason' => "Same event already tried as #{$hit->id} (\"" . Str::limit($hit->title, 60)
            . "\"), which failed the fact-check ({$hit->review_status}); no newer development, so no second run."] : null;
    }

    /** The newest matching post for the same event and development, among $scope. */
    private static function find(Post $post, array $package, \Closure $scope): ?Post
    {
        if (! (bool) (int) Setting::get('research_verify_event_identity', '1')) {
            return null;
        }
        $key = (string) ($package['event_key'] ?? '');
        $date = self::date($package['event']['event_date'] ?? null);
        if ($key === '' && ! $date) {
            return null;
        }
        $hasKey = $key !== '' && ! str_starts_with($key, 'undated');

        $candidates = Post::where('id', '!=', (int) $post->id)
            ->where($scope)
            ->where('created_at', '>=', now()->subDays(7))
            ->where(function ($q) use ($key, $hasKey, $date) {
                if ($hasKey) {
                    $q->orWhere('event_key', $key);
                }
                if ($date) {
                    $q->orWhereBetween('event_date', [date('Y-m-d', $date - 86400), date('Y-m-d', $date + 86400)]);
                }
            })
            ->latest('id')->limit(40)->get();

        $mine = null;
        foreach ($candidates as $other) {
            $theirs = (array) ($other->research_package ?? []);
            if (empty($theirs['event'])) {
                continue;
            }
            $sameKey = $hasKey && $other->event_key === $key;
            if (! $sameKey) {
                $mine ??= self::embed(self::eventText($package));
                $score = self::similarity($mine, self::eventText($theirs));
                if ($score === null || $score < (float) Setting::get('same_event_similarity', '0.80')) {
                    continue;
                }
            }
            if (self::isNewDevelopment($package, $theirs)) {
                continue;   // the same event, but a genuinely newer development: an update is allowed
            }

            return $other;
        }

        return null;
    }

    /** Ours is later-dated AND says something different from theirs. */
    public static function isNewDevelopment(array $ours, array $theirs): bool
    {
        $a = self::date($ours['latest_development']['date'] ?? null);
        $b = self::date($theirs['latest_development']['date'] ?? null);
        if (! $a || ! $b || $a <= $b) {
            return false;
        }
        $mine = trim((string) ($ours['latest_development']['summary'] ?? ''));
        $other = trim((string) ($theirs['latest_development']['summary'] ?? ''));
        if ($mine === '' || $other === '') {
            return true;   // nothing to compare: the later date decides, as before
        }
        $score = self::similarity(self::embed($mine), $other);

        return $score === null || $score < (float) Setting::get('same_development_similarity', '0.75');
    }

    private static function eventText(array $package): string
    {
        $e = (array) ($package['event'] ?? []);

        return trim(($e['title'] ?? '') . '. ' . ($e['what_happened'] ?? ''), '. ');
    }

    private static function similarity(?array $mine, string $text): ?float
    {
        if (! $mine || trim($text) === '') {
            return null;
        }
        $other = self::embed($text);
        if (! $other || count($other) !== count($mine)) {
            return null;
        }
        $dot = $na = $nb = 0.0;
        foreach ($mine as $i => $v) {
            $dot += $v * $other[$i];
            $na += $v * $v;
            $nb += $other[$i] * $other[$i];
        }

        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : null;
    }

    /** @var array<string, array|null> one run embeds each text once */
    private static array $cache = [];

    private static function embed(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $k = md5($text);
        if (! array_key_exists($k, self::$cache)) {
            if (count(self::$cache) > 200) {
                self::$cache = [];
            }
            self::$cache[$k] = app(Deduplicator::class)->embed(Str::limit($text, 2000, ''));
        }

        return self::$cache[$k];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    private static function date(mixed $value): ?int
    {
        $s = trim((string) $value);

        return $s !== '' && ($t = strtotime(substr($s, 0, 10))) ? $t : null;
    }
}
