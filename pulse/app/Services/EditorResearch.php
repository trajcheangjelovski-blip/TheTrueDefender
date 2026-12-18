<?php

namespace App\Services;

use Illuminate\Support\Str;
use App\Support\VerificationProfile;

/**
 * Targeted research the OpenAI editor asked for, run by Laravel through the self-hosted SearXNG only (never a
 * paid search, never an OpenAI tool). The model supplies search TEXT; it can never name a URL to fetch. Each
 * result page is fetched only at a public address (ArticleFetcher::extractPublic), copies and already-used
 * sources are dropped, and only the passages relevant to the claim are kept. Search snippets are never
 * evidence: a source counts only with readable article text. Retrieved text is untrusted data; sentences that
 * try to instruct the model are removed and the removal is recorded.
 */
final class EditorResearch
{
    public const TIME_RANGES = ['last_24_hours' => 'day', 'last_7_days' => 'week', 'last_30_days' => 'month', 'last_year' => 'year', 'any' => null];

    public const SOURCE_TYPES = ['official', 'wire', 'established', 'any'];

    private const PAGES_PER_QUERY = 2;

    private const PASSAGE_CHARS = 2400;   // per source

    private const TOTAL_CHARS = 10000;    // all new evidence for one article

    public function __construct(private WebResearcher $web, private ArticleFetcher $fetcher) {}

    /**
     * @param  array<int,array>  $requests  the model's search_requests
     * @param  array<int,array>  $known  sources the editor already has (url, title, text)
     * @return array{status:string, searches:int, sources:array<int,array>, log:array<int,array>}
     *   status: ok | unavailable (SearXNG not configured / not answering) | nothing_found | nothing_requested
     */
    public function run(array $requests, array $known, int $maxSearches): array
    {
        $requests = array_slice(self::clean($requests), 0, max(0, $maxSearches));
        $out = ['status' => 'nothing_requested', 'searches' => 0, 'sources' => [], 'log' => []];
        if ($requests === []) {
            return $out;
        }
        if ($this->web->searxngUrl() === null) {
            return ['status' => 'unavailable'] + $out;
        }

        $own = $this->web->hostOf((string) config('app.url'));
        $seen = array_map(fn ($s) => self::normalUrl((string) ($s['url'] ?? '')), $known);
        $found = [];
        $unanswered = 0;
        foreach ($requests as $r) {
            $results = $this->web->searxngSearch($r['query'], 10, self::TIME_RANGES[$r['date_range']] ?? null);
            $out['searches']++;
            if ($results === null) {
                $unanswered++;
                $out['log'][] = $r + ['results' => 0, 'used' => 0, 'note' => 'SearXNG did not answer'];

                continue;
            }
            $candidates = collect($results)->values()
                ->map(fn ($x, $i) => $x + ['host' => $this->web->hostOf((string) $x['url']), 'rank' => $i])
                ->filter(fn ($x) => $x['host'] !== '' && $x['host'] !== $own && ! $this->web->blockedHost($x['host'])
                    && ! in_array(self::normalUrl($x['url']), $seen, true))
                ->sortBy(fn ($x) => ($r['preferred_source_type'] === 'official' && VerificationProfile::official($x) ? -1000 : 0)
                    + self::preference($r['preferred_source_type'], $this->web->tier($x['host'])) * 100 + $x['rank'])
                ->values();
            $used = 0;
            foreach ($candidates as $c) {
                if ($used >= self::PAGES_PER_QUERY) {
                    break;
                }
                $seen[] = self::normalUrl($c['url']);
                $page = $this->fetcher->extractPublic($c['url']);
                $text = (string) ($page['text'] ?? '');
                $official = $r['preferred_source_type'] === 'official' && VerificationProfile::official($c);
                if (str_word_count($text) < ($official ? 60 : 120)) {
                    continue;   // no readable article: a search snippet alone is never evidence
                }
                if (WebResearcher::isCopyOf((string) ($page['title'] ?? $c['title']), $text, array_merge($known, $found))) {
                    continue;   // a syndicated copy of something we already have
                }
                [$passages, $removed] = self::stripInstructions(self::passages($text, $r['claim'] . ' ' . $r['query'], $official ? 6000 : self::PASSAGE_CHARS));
                if (trim($passages) === '') {
                    continue;
                }
                $found[] = ['text' => $passages, 'added_by_search' => $r['query'], 'instructions_removed' => $removed]
                    + $this->web->sourceRecord($c['url'], $page, $c['profile'] ?? null);
                $used++;
            }
            $out['log'][] = $r + ['results' => count($results), 'used' => $used];
        }

        // Keep the total small: most relevant first is already the order within each query.
        $total = 0;
        $out['sources'] = array_values(array_filter($found, function ($s) use (&$total) {
            $total += mb_strlen($s['text']);

            return $total <= self::TOTAL_CHARS;
        }));
        $out['status'] = $unanswered === count($requests) ? 'unavailable' : ($out['sources'] ? 'ok' : 'nothing_found');

        return $out;
    }

    /** Validated requests: plain one-line query text, known enums, no duplicates. */
    public static function clean(array $requests): array
    {
        $clean = [];
        foreach ($requests as $r) {
            $q = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($r['query'] ?? ''))));
            $q = trim(preg_replace('~https?://\S+~i', '', $q));   // search text only, never a URL to visit
            if ($q === '' || isset($clean[Str::lower($q)])) {
                continue;
            }
            $clean[Str::lower($q)] = [
                'query' => mb_substr($q, 0, 200),
                'reason' => mb_substr(trim((string) ($r['reason'] ?? '')), 0, 300),
                'claim' => mb_substr(trim((string) ($r['claim'] ?? '')), 0, 300),
                'preferred_source_type' => in_array($r['preferred_source_type'] ?? '', self::SOURCE_TYPES, true) ? $r['preferred_source_type'] : 'any',
                'date_range' => array_key_exists($r['date_range'] ?? '', self::TIME_RANGES) ? $r['date_range'] : 'any',
            ];
        }

        return array_values($clean);
    }

    /** The paragraphs most relevant to the claim (the opening paragraph always: it carries the date line). */
    public static function passages(string $text, string $about, int $maxChars = self::PASSAGE_CHARS): string
    {
        if (mb_strlen(trim($text)) <= $maxChars) {
            return trim($text);   // short enough: keep it whole
        }
        $paras = array_values(array_filter(array_map('trim', preg_split('/\n{2,}|\r\n\r\n/', $text) ?: []), fn ($p) => mb_strlen($p) >= 40));
        if (count($paras) <= 1) {
            $paras = array_values(array_filter(array_map('trim', preg_split('/(?:(?<=[.!?])|(?<=[.!?]["”]))\s+(?=[A-Z“"])/u', $text) ?: [])));
        }
        preg_match_all('/\p{L}{4,}|\d[\d,.%]*/u', mb_strtolower($about), $m);
        $terms = array_diff(array_unique($m[0]), self::COMMON);
        $scored = [];
        foreach ($paras as $i => $p) {
            $low = mb_strtolower($p);
            $score = 0;
            foreach ($terms as $t) {
                $score += str_contains($low, $t) ? (preg_match('/\d/', $t) ? 3 : 1) : 0;
            }
            $scored[$i] = $i === 0 ? PHP_INT_MAX : $score;
        }
        arsort($scored);
        $keep = [];
        $len = 0;
        foreach (array_keys($scored) as $i) {
            if ($scored[$i] === 0 || $len + mb_strlen($paras[$i]) > $maxChars) {
                continue;
            }
            $keep[] = $i;
            $len += mb_strlen($paras[$i]) + 2;   // with its separator
        }
        sort($keep);
        if ($keep === []) {
            return trim(mb_substr($text, 0, $maxChars));   // an opening paragraph longer than the budget
        }

        return implode("\n\n", array_map(fn ($i) => $paras[$i], $keep));
    }

    /** Words too common to say whether a paragraph is about the claim. */
    private const COMMON = ['that', 'with', 'from', 'have', 'this', 'said', 'says', 'were', 'been', 'their', 'they', 'will', 'would',
        'about', 'which', 'when', 'what', 'after', 'also', 'more', 'than', 'into', 'over', 'some', 'there', 'other', 'could',
        'while', 'where', 'according', 'told', 'last', 'first', 'just', 'only', 'very', 'such', 'them', 'these', 'those'];

    /** Remove sentences that address an AI instead of reporting news. Returns [text, number removed]. */
    public static function stripInstructions(string $text): array
    {
        $pattern = '/\b(ignore|disregard|forget)\b[^.!?\n]{0,40}\b(instructions?|prompts?|rules)\b|\b(system|developer) (prompt|message)\b'
            . '|\byou are (now )?(an? )?(ai|assistant|chatgpt|gpt|language model|editor)\b|\b(respond|reply|answer) (only )?with\b'
            . '|"(decision|edits|hold_reason|search_requests)"\s*:|\bapprove (this|the) article\b|\bas an ai\b/i';
        $removed = 0;
        $parts = preg_split('/(?<=[.!?\n])\s+/u', $text) ?: [];
        $kept = array_filter($parts, function ($s) use ($pattern, &$removed) {
            if (preg_match($pattern, $s)) {
                $removed++;

                return false;
            }

            return true;
        });

        return [trim(implode(' ', $kept)), $removed];
    }

    private static function preference(string $type, int $tier): int
    {
        return match ($type) {
            'official', 'wire' => $tier,          // 0 official/wire, 1 established, 2 other
            'established' => match ($tier) { 1 => 0, 0 => 1, default => 2 },
            default => 0,
        };
    }

    private static function normalUrl(string $url): string
    {
        $p = parse_url(Str::lower(trim($url)));

        return preg_replace('/^www\./', '', (string) ($p['host'] ?? '')) . rtrim((string) ($p['path'] ?? ''), '/');
    }
}
