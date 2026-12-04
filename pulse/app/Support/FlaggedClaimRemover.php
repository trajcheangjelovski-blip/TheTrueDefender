<?php

namespace App\Support;

/**
 * Last step of the fact-check loop when the writer could not fix everything:
 * delete every sentence that contains a claim the fact-check blocked on
 * (critical issues and unverified claims), instead of holding the story.
 *
 * Removing text cannot add an error. It is applied only when every blocking
 * claim is found word for word in the article, and the trimmed article must
 * pass the deterministic checks again (quotes, names, numbers, figures,
 * political rules). Otherwise the story stays held as before. Minor issues
 * never block, as in the fact-check itself.
 */
class FlaggedClaimRemover
{
    /** @return array{0:array,1:array}|null [$draft, $factCheck] or null when not applicable */
    public static function apply(array $draft, array $fc, array $sources, ?array $research): ?array
    {
        if ((int) ($fc['claims_checked'] ?? 0) === 0 || ! in_array($fc['verdict'] ?? '', ['needs_rewrite', 'needs_research'], true)) {
            return null;   // nothing was checked (e.g. the AI call failed): stay held
        }

        $claims = [];
        foreach ((array) ($fc['issues'] ?? []) as $i) {
            if (($i['severity'] ?? '') === 'critical') {
                $claims[] = (string) ($i['claim'] ?? '');
            }
        }
        foreach ((array) ($fc['unverified'] ?? []) as $c) {
            $claims[] = (string) $c;
        }
        $claims = array_values(array_unique(array_filter(array_map(fn ($c) => self::cleanClaim($c), $claims), fn ($c) => mb_strlen($c) >= 4)));
        if ($claims === []) {
            return null;
        }

        $body = (string) ($draft['body'] ?? '');
        $splitter = '/(?<=[.!?]|[.!?]["\x{201D}\x{2019}])\s+(?=["\x{201C}\x{2018}]?[A-Z0-9])/u';

        // Every blocking claim must hit at least one sentence (word for word, or for a
        // described claim most of its key words), and at most 2 sentences per claim.
        $hits = array_fill_keys(array_keys($claims), 0);
        preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $body, $paras);
        foreach ($paras[1] as $inner) {
            foreach (preg_split($splitter, $inner) as $sentence) {
                foreach ($claims as $k => $c) {
                    if (self::hits(self::norm(strip_tags($sentence)), $c)) {
                        $hits[$k]++;
                    }
                }
            }
        }
        foreach ($hits as $n) {
            if ($n === 0 || $n > 2) {
                return null;   // a claim we cannot locate (or that is spread everywhere): stay held
            }
        }

        $removed = [];
        $out = preg_replace_callback('#<p\b([^>]*)>(.*?)</p>#is', function ($m) use ($claims, $splitter, &$removed) {
            $keep = [];
            foreach (preg_split($splitter, $m[2]) as $s) {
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

        // The trimmed article must pass the deterministic checks on its own.
        $again = array_merge(
            ExactQuoteVerifier::findings($out, $sources, []),
            NamedEntityVerifier::findings($out, $sources, []),
            NumberUnitCheck::findings($out, $sources),
            FigureCheck::findings($out, $research),
            PoliticalCheck::findings($out, $research),
        );
        if (array_filter($again, fn ($i) => ($i['severity'] ?? '') === 'critical')) {
            return null;
        }

        $draft['body'] = trim(preg_replace("/\n{3,}/", "\n\n", (string) $out));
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

    private static function cleanClaim(string $c): string
    {
        $c = self::norm($c);
        $c = preg_replace('/\s*(\.\.\.|\x{2026})\s*$/u', '', $c);
        $c = preg_replace('/^(\.\.\.|\x{2026})\s*/u', '', $c);
        $c = preg_split('/\s+\(|,\s+as\s+|;\s+/u', $c)[0];

        return trim($c, " \t\"'.,");
    }

    /** Exact containment, or (for a described claim) at least 60% of its key words, min. 3. */
    private static function hits(string $sentence, string $claim): bool
    {
        if (str_contains($sentence, $claim)) {
            return true;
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
