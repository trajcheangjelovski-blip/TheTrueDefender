<?php

namespace App\Support;

/**
 * Last step of the fact-check loop when the writer could not fix everything:
 * delete every sentence that contains a claim the fact-check blocked on
 * (critical issues and unverified claims), instead of holding the story.
 *
 * Removing text cannot add an error. apply() is used only when every blocking
 * claim is found in the article (word for word, through a phrase the finding
 * quotes, or most of its key words), and the trimmed article must pass the
 * deterministic checks again (quotes, names, numbers, figures, political rules).
 * trim() removes only the claims it can locate; its result must be fact-checked
 * again by the caller. Otherwise the story stays held as before. Minor issues
 * never block, as in the fact-check itself.
 */
class FlaggedClaimRemover
{
    private const SPLITTER = '/(?<=[.!?]|[.!?]["\x{201D}\x{2019}])\s+(?=["\x{201C}\x{2018}]?[A-Z0-9])/u';

    /** @return array{0:array,1:array}|null [$draft, $factCheck] or null when not applicable */
    public static function apply(array $draft, array $fc, array $sources, ?array $research): ?array
    {
        $claims = self::blockingClaims($fc);
        if (! $claims) {
            return null;
        }

        $body = (string) ($draft['body'] ?? '');
        // Every blocking claim must hit at least one sentence and at most 2 sentences.
        foreach (self::hitCounts($body, $claims) as $n) {
            if ($n === 0 || $n > 2) {
                return null;   // a claim we cannot locate (or that is spread everywhere): stay held
            }
        }

        [$out, $removed] = self::removeSentences($body, $claims);
        if (! self::stillClean($out, $sources, $research, $body)) {
            return null;
        }

        $draft['body'] = $out;
        $minor = array_values(array_filter((array) ($fc['issues'] ?? []), fn ($i) => ($i['severity'] ?? '') !== 'critical'));
        $fc = array_merge($fc, [
            'verdict' => 'ready',
            'critical' => 0,
            'issues' => $minor,
            'unverified' => [],
            'auto_removed' => $removed,
            'summary' => trim(($fc['summary'] ?? '') . ' Sentences the fact-check could not verify were removed (' . count($removed) . ').'),
        ]);

        return [$draft, $fc];
    }

    /**
     * Partial version, for when apply() cannot locate every blocking claim (the checker often
     * describes a claim instead of quoting it). Removes the sentences of the claims it CAN
     * locate (1-2 sentences each) and returns the trimmed body. It decides nothing: the
     * caller must have the trimmed article fact-checked again.
     *
     * @return array{body:string,removed:array<int,string>}|null
     */
    public static function trim(array $draft, array $fc, array $sources, ?array $research): ?array
    {
        $claims = self::blockingClaims($fc);
        if (! $claims) {
            return null;
        }
        $body = (string) ($draft['body'] ?? '');
        $hits = self::hitCounts($body, $claims);
        $located = array_values(array_filter($claims, fn ($c, $k) => $hits[$k] >= 1 && $hits[$k] <= 2, ARRAY_FILTER_USE_BOTH));
        if ($located === []) {
            return null;
        }

        [$out, $removed] = self::removeSentences($body, $located);
        if (! $removed || ! self::stillClean($out, $sources, $research, $body)) {
            return null;
        }

        return ['body' => $out, 'removed' => $removed];
    }

    /**
     * Blocking claims (critical issues and unverified claims), each with the phrases the
     * finding quotes from the article. Null when nothing was checked or nothing blocks.
     *
     * @return array<int,array{text:string,phrases:array<int,string>}>|null
     */
    private static function blockingClaims(array $fc): ?array
    {
        if ((int) ($fc['claims_checked'] ?? 0) === 0 || ! in_array($fc['verdict'] ?? '', ['needs_rewrite', 'needs_research'], true)) {
            return null;   // nothing was checked (e.g. the AI call failed): stay held
        }

        $raw = [];
        foreach ((array) ($fc['issues'] ?? []) as $i) {
            if (($i['severity'] ?? '') === 'critical') {
                $raw[] = (string) ($i['claim'] ?? '');
            }
        }
        foreach ((array) ($fc['unverified'] ?? []) as $c) {
            $raw[] = (string) $c;
        }

        $claims = [];
        foreach (array_unique($raw) as $r) {
            $text = self::cleanClaim($r);
            if (mb_strlen($text) >= 4 && ! isset($claims[$text])) {
                $claims[$text] = ['text' => $text, 'phrases' => self::quotedPhrases($r)];
            }
        }

        return $claims ? array_values($claims) : null;
    }

    /** @return array<int,int> number of sentences each claim hits */
    private static function hitCounts(string $body, array $claims): array
    {
        $hits = array_fill_keys(array_keys($claims), 0);
        preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $body, $paras);
        foreach ($paras[1] as $inner) {
            foreach (preg_split(self::SPLITTER, $inner) as $sentence) {
                $text = self::norm(strip_tags($sentence));
                foreach ($claims as $k => $c) {
                    if (self::hits($text, $c)) {
                        $hits[$k]++;
                    }
                }
            }
        }

        return $hits;
    }

    /** @return array{0:string,1:array<int,string>} [body, removed sentences] */
    private static function removeSentences(string $body, array $claims): array
    {
        $removed = [];
        $out = preg_replace_callback('#<p\b([^>]*)>(.*?)</p>#is', function ($m) use ($claims, &$removed) {
            $keep = [];
            foreach (preg_split(self::SPLITTER, $m[2]) as $s) {
                $text = self::norm(strip_tags($s));
                $hit = false;
                foreach ($claims as $c) {
                    if (self::hits($text, $c)) {
                        $hit = true;
                        break;
                    }
                }
                if ($hit) {
                    $removed[] = trim(strip_tags($s));
                } else {
                    $keep[] = $s;
                }
            }

            return $keep ? '<p' . $m[1] . '>' . trim(implode(' ', $keep)) . '</p>' : '';
        }, $body);

        return [trim(preg_replace("/\n{3,}/", "\n\n", (string) $out)), $removed];
    }

    /** The trimmed article must pass the deterministic checks on its own. */
    private static function stillClean(string $out, array $sources, ?array $research, string $before = ''): bool
    {
        // #95 (7 Dec): removing "Steve Fulop, CEO of the Partnership for New York City, said…" left a bare "Fulop said".
        if (count(EditorialStandards::personIntroProblems($out, $research)) > count(EditorialStandards::personIntroProblems($before, $research))) {
            return false;
        }
        $again = array_merge(
            ExactQuoteVerifier::findings($out, $sources, []),
            NamedEntityVerifier::findings($out, $sources, []),
            NumberUnitCheck::findings($out, $sources),
            FigureCheck::findings($out, $research),
            PoliticalCheck::findings($out, $research),
        );

        return ! array_filter($again, fn ($i) => ($i['severity'] ?? '') === 'critical');
    }

    /**
     * Phrases (3+ words) a finding quotes from the article: "The article states the request
     * was filed in a 'lower court in Kansas'" gives "lower court in kansas".
     *
     * @return array<int,string>
     */
    private static function quotedPhrases(string $claim): array
    {
        $c = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], html_entity_decode($claim, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        preg_match_all('/"([^"]{6,200})"|(?<![\p{L}\p{N}])\'([^\']{6,200})\'(?![\p{L}\p{N}])/u', $c, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $phrase = trim(self::norm(($x[1] ?? '') !== '' ? $x[1] : ($x[2] ?? '')), " \t.,;:");
            if (count(preg_split('/\s+/u', $phrase)) >= 3) {
                $out[] = $phrase;
            }
        }

        return array_values(array_unique($out));
    }

    private static function cleanClaim(string $c): string
    {
        $c = self::norm($c);
        $c = preg_replace('/\s*(\.\.\.|\x{2026})\s*$/u', '', $c);
        $c = preg_replace('/^(\.\.\.|\x{2026})\s*/u', '', $c);
        $c = preg_split('/\s+\(|,\s+as\s+|;\s+/u', $c)[0];

        return trim($c, " \t\"'.,");
    }

    /** Exact containment, a phrase the finding quotes, or (for a described claim) at least 60% of its key words, min. 3. */
    private static function hits(string $sentence, array $c): bool
    {
        $claim = $c['text'];
        if (str_contains($sentence, $claim)) {
            return true;
        }
        foreach ($c['phrases'] as $phrase) {
            if (str_contains($sentence, $phrase)) {
                return true;
            }
        }
        preg_match_all('/[\p{L}\p{N}]{4,}/u', $claim, $w);
        $stop = ['that', 'this', 'with', 'from', 'were', 'have', 'been', 'their', 'which', 'article', 'sources', 'source', 'specific', 'states', 'stated', 'claim', 'only', 'mention'];
        $words = array_values(array_unique(array_diff($w[0], $stop)));
        if (count($words) < 3) {
            return false;
        }
        $found = 0;
        foreach ($words as $x) {
            if (str_contains($sentence, $x)) {
                $found++;
            }
        }

        return $found / count($words) >= 0.6;
    }

    private static function norm(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $s);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }
}
