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
        $claims = array_values(array_unique(array_filter(array_map(fn ($c) => self::norm($c), $claims), fn ($c) => mb_strlen($c) >= 4)));
        if ($claims === []) {
            return null;
        }

        $body = (string) ($draft['body'] ?? '');
        $plain = self::norm(strip_tags($body));
        foreach ($claims as $c) {
            if (! str_contains($plain, $c)) {
                return null;   // a blocking claim we cannot locate exactly: stay held
            }
        }

        $removed = [];
        $out = preg_replace_callback('#<p\b([^>]*)>(.*?)</p>#is', function ($m) use ($claims, &$removed) {
            $sentences = preg_split('/(?<=[.!?]|[.!?]["\x{201D}\x{2019}])\s+(?=["\x{201C}\x{2018}]?[A-Z0-9])/u', $m[2]);
            $keep = [];
            foreach ($sentences as $s) {
                $text = self::norm(strip_tags($s));
                $hit = false;
                foreach ($claims as $c) {
                    if (str_contains($text, $c)) {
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

        $stillThere = self::norm(strip_tags((string) $out));
        foreach ($claims as $c) {
            if (str_contains($stillThere, $c)) {
                return null;   // e.g. the claim sits in a heading or list: stay held
            }
        }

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

    private static function norm(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $s);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }
}
