<?php

namespace App\Support;

use App\Models\Post;
use App\Models\Setting;
use App\Services\Deduplicator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Which published articles are really about the same subject as this one —
 * the only ones an article may link to.
 *
 * 8 Dec 2026: 45 of 49 internal links on the site pointed to unrelated articles
 * ("Metreweli" (MI6) -> a CIA/Iran story 12 times, "Trump Tower" -> a Supreme
 * Court case, "Lamppost Pizza" -> a missing-boy story). Both the AI linker and
 * the "Related:" line were offered the NEWEST articles, not related ones.
 *
 * Related = cosine of the embeddings of headline + summary. Measured on the
 * site's links: related pairs 0.50-0.76, unrelated pairs up to 0.50.
 * Without the embedding service nothing is related (no link beats a wrong one).
 */
class RelatedPosts
{
    /** @return Collection<int, array{post: Post, score: float}> most similar first */
    public static function for(Post $post, int $limit = 6, ?float $min = null): Collection
    {
        $min ??= (float) Setting::get('internal_link_similarity', '0.50');
        $mine = self::vector($post);
        if (! $mine) {
            return collect();
        }

        return Post::published()->whereKeyNot($post->id)
            ->where('published_at', '>=', now()->subDays(60))
            ->latest('published_at')->take(80)->get()
            ->map(fn (Post $p) => ['post' => $p, 'score' => self::cosine($mine, self::vector($p))])
            ->filter(fn ($r) => $r['score'] !== null && $r['score'] >= $min)
            ->sortByDesc('score')->take($limit)->values();
    }

    /** Does the linked phrase name something the target article is about? (shares a real word with its headline/summary) */
    public static function anchorFits(string $anchor, string $title, string $excerpt = ''): bool
    {
        return (bool) array_intersect_key(self::words($anchor), self::words($title . ' ' . $excerpt));
    }

    private static function words(string $text): array
    {
        static $stop = ['that', 'this', 'with', 'from', 'have', 'after', 'over', 'into', 'about', 'their', 'they', 'were',
            'will', 'said', 'says', 'amid', 'than', 'more', 'what', 'when', 'which', 'while', 'would', 'could', 'been', 'also',
            'news', 'new', 'state', 'states', 'united', 'office', 'department', 'county', 'city', 'house', 'president', 'report', 'release'];
        preg_match_all('/\p{L}{4,}/u', mb_strtolower(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $m);

        return array_diff_key(array_flip($m[0]), array_flip($stop));
    }

    private static function vector(Post $post): ?array
    {
        $text = trim($post->title . '. ' . strip_tags((string) $post->excerpt));
        if ($text === '.') {
            return null;
        }
        $key = 'post-embed:' . md5($text);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $v = app(Deduplicator::class)->embed($text);
        if ($v) {
            Cache::put($key, $v, now()->addDays(30));
        }

        return $v;
    }

    private static function cosine(?array $a, ?array $b): ?float
    {
        if (! $a || ! $b || count($a) !== count($b)) {
            return null;
        }
        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $v) {
            $dot += $v * $b[$i];
            $na += $v * $v;
            $nb += $b[$i] * $b[$i];
        }

        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : null;
    }

    /**
     * The "Related: <headline>" line for an article left with no links: the most
     * similar article (stricter bar, since nothing checks the phrase), or none.
     */
    public static function fallbackLine(Post $post): ?string
    {
        $best = self::for($post, 1, (float) Setting::get('related_line_similarity', '0.60'))->first();

        return $best ? '<p class="related-inline">Related: <a href="' . route('post.show', $best['post']) . '">'
            . e($best['post']->title) . '</a></p>' : null;
    }
}
