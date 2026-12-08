<?php

namespace App\Support;

/**
 * Deterministic check of what a HEADLINE (and excerpt) claims, against the source texts and the article body.
 *
 * 7 Dec 2026: "Thomas Begay, Last Original Navajo Code Talker, Dies at 101" was published. Every source said
 * "one of the last surviving Navajo Code Talkers"; "original" came from a sentence about the original 29, who
 * got Gold Medals (Begay got Silver). The fact-check read the body and missed the headline. Then the SEO step
 * suggested "Thomas Begay: Last Navajo Code Talker Dies" — backed only by a sentence about Peter MacDonald.
 *
 * An ABSOLUTE term (last, first, only, sole, original, never, every, all, oldest, largest, record…) is backed
 * only by a source SENTENCE that
 *   - uses the same term followed closely by the same qualifiers ("last" + "original" + "Navajo"…; "surviving",
 *     "remaining" and "living" count as one);
 *   - is not weaker: "one of the last" / "among the first" does not back "the last" / "the first";
 *   - is about the same subject: when the claim names its subject before the term ("Thomas Begay … Last"),
 *     another proper name may not stand between that subject and the term in the source sentence
 *     ("Begay's death leaves … Peter MacDonald as the last surviving…" is about MacDonald).
 * NUMBERS in the headline must appear in a source. Whatever the headline claims must also be in the body.
 *
 * No model calls. Findings have the same shape as ExactQuoteVerifier's and join the fact-check, so the existing
 * fix loop tells the writer to rewrite the headline; an unfixed finding blocks publication.
 */
class HeadlineClaimCheck
{
    /** Words that make a superlative or exclusive claim. */
    public const ABSOLUTES = [
        'last', 'first', 'only', 'sole', 'lone', 'original', 'never', 'every', 'all', 'none',
        'oldest', 'youngest', 'largest', 'biggest', 'smallest', 'deadliest', 'worst',
        'highest', 'lowest', 'longest', 'shortest', 'fastest', 'record', 'unprecedented',
    ];

    /** "last week", "first lady", "all-time"…: an ordinary phrase, not a superlative claim. */
    private const IGNORE_NEXT = [
        'week', 'weekend', 'month', 'year', 'years', 'night', 'day', 'days', 'season', 'minute', 'minutes',
        'quarter', 'lady', 'amendment', 'responder', 'responders', 'round', 'half', 'time', 'times', 'call',
        'words', 'rites', 'star', 'stars', 'hands', 'clear', 'out', 'over', 'but', 'of', 'in', 'about',
    ];

    private const STOP = [
        'a', 'an', 'the', 'of', 'to', 'in', 'on', 'for', 'and', 'or', 'by', 'with', 'at', 'from', 'as', 'is', 'are',
        'was', 'were', 'be', 'been', 'has', 'have', 'had', 'his', 'her', 'its', 'their', 'our', 'this', 'that', 'who',
        'after', 'before', 'over', 'into', 'than', 'one', 'dies', 'die', 'died', 'says', 'said', 'say', 'now',
    ];

    /**
     * Words that END the phrase an absolute term describes. 8 Dec 2026: "the sole occupant who died when…" took
     * "died" and "when" as qualifiers, so the source's "the aircraft's sole occupant" did not back it; "the oldest
     * suspect in chef…" needed "chef" next to "oldest". The claim is the noun phrase, not the rest of the sentence.
     */
    private const END_PHRASE = [
        'who', 'whom', 'whose', 'which', 'that', 'when', 'where', 'while', 'because', 'if', 'after', 'before', 'as',
        'and', 'or', 'but', 'to', 'in', 'on', 'at', 'for', 'from', 'of', 'with', 'by', 'into', 'since', 'amid', 'during',
        'was', 'were', 'is', 'are', 'has', 'have', 'had', 'will', 'would', 'could', 'can', 'said', 'says',
    ];

    /** Paraphrases that mean the same qualifier. */
    private const SAME = [
        'surviving' => ['surviving', 'remaining', 'living', 'alive', 'survivor'],
        'remaining' => ['surviving', 'remaining', 'living', 'alive', 'survivor'],
        'living' => ['surviving', 'remaining', 'living', 'alive', 'survivor'],
    ];

    /** How far after the term a qualifier may stand in the source ("last two surviving Navajo"). */
    private const WINDOW = 5;

    /** @return array<int,array{claim:string,problem:string,severity:string,fix:string}> */
    public static function findings(string $title, string $bodyHtml, array $sources, string $excerpt = ''): array
    {
        $evidence = [];
        foreach ($sources as $s) {
            array_push($evidence, ...self::sentences((string) ($s['text'] ?? '')));
        }
        if (! $evidence) {
            return [];   // nothing to check against (the research stage holds such stories)
        }
        $bodyText = html_entity_decode(strip_tags(str_replace('</p>', '</p> ', $bodyHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body = self::sentences($bodyText);
        $out = [];
        foreach (array_filter(['headline' => $title, 'excerpt' => $excerpt]) as $where => $text) {
            foreach (self::absoluteClaims($text) as $claim) {
                if (! self::supported($evidence, $claim)) {
                    $hint = self::sourceWording($evidence, $claim['term']);
                    $out[] = [
                        'claim' => $text,
                        'problem' => "The {$where} says \"{$claim['phrase']}\", but no source says that about this subject: an absolute claim (\"{$claim['term']}\") must match the sources exactly."
                            . ($hint ? " The sources say \"{$hint}\"." : ''),
                        'severity' => 'critical',
                        'fix' => "Rewrite the {$where} so it states only what the sources state" . ($hint ? " (for example \"{$hint}\")" : '')
                            . '. Never add "' . $claim['term'] . '" or any other superlative a source does not use, and keep "one of the" where the sources have it.',
                    ];
                } elseif ($where === 'headline' && ! self::supported($body, $claim)) {
                    $out[] = [
                        'claim' => $text,
                        'problem' => "The headline says \"{$claim['phrase']}\", but the article body never says it: headline and article must agree.",
                        'severity' => 'critical',
                        'fix' => 'State that fact in the article body exactly as the sources do, or remove it from the headline.',
                    ];
                }
            }
        }
        $flat = array_map(fn ($s) => array_column($s, 'w'), $evidence);
        $bodyFlat = [array_column(array_merge([], ...$body ?: [[]]), 'w')];
        foreach (self::numbers($title) as $n) {
            if (! self::numberIn($flat, $n)) {
                $out[] = ['claim' => $title, 'problem' => "The headline states \"{$n}\", which no source states.", 'severity' => 'critical',
                    'fix' => 'Use only a figure a source states, exactly as it states it, or remove the figure from the headline.'];
            } elseif (! self::numberIn($bodyFlat, $n)) {
                $out[] = ['claim' => $title, 'problem' => "The headline states \"{$n}\", but the article body does not.", 'severity' => 'critical',
                    'fix' => 'State the figure in the body exactly as the sources do, or remove it from the headline.'];
            }
        }

        return $out;
    }

    /**
     * Absolute claims a new text (e.g. an SEO meta title the AI suggested, or the first rewrite's headline) makes
     * that the reference text (the article, or the source) does not back. Used to reject such a text.
     *
     * @return array<int,string> the unsupported phrases
     */
    public static function unsupportedAbsolutes(string $text, string $referenceText): array
    {
        $ref = self::sentences($referenceText);
        $bad = [];
        foreach (self::absoluteClaims($text) as $claim) {
            if (! self::supported($ref, $claim)) {
                $bad[] = $claim['phrase'];
            }
        }

        return $bad;
    }

    /**
     * @return array<int,array{term:string, qualifiers:array<int,string>, phrase:string, partitive:bool, subject:array<int,string>}>
     */
    public static function absoluteClaims(string $text): array
    {
        $tokens = array_merge([], ...self::sentences($text) ?: [[]]);
        $words = array_column($tokens, 'w');
        $claims = [];
        foreach ($words as $i => $t) {
            if (! in_array($t, self::ABSOLUTES, true)) {
                continue;
            }
            $next = $words[$i + 1] ?? null;
            if ($next === null || in_array($next, self::IGNORE_NEXT, true) || preg_match('/^\d/', $next)) {
                continue;   // "last week", "first 100 days", a headline ending in the word
            }
            $qualifiers = [];
            for ($j = $i + 1; $j < count($words) && count($qualifiers) < 3; $j++) {
                if (in_array($words[$j], self::END_PHRASE, true) && $j > $i + 1) {
                    break;   // the phrase the term describes has ended ("sole occupant | who died")
                }
                if (! in_array($words[$j], self::STOP, true) && ! in_array($words[$j], self::ABSOLUTES, true)) {
                    $qualifiers[] = $words[$j];
                }
            }
            if (! $qualifiers) {
                continue;
            }
            $subject = [];
            for ($k = 0; $k < $i; $k++) {
                if ($tokens[$k]['cap'] && ! in_array($words[$k], self::STOP, true)) {
                    $subject[] = $words[$k];
                }
            }
            $claims[] = [
                'term' => $t,
                'qualifiers' => $qualifiers,
                'phrase' => implode(' ', array_slice($words, $i, min(4, count($words) - $i))),
                'partitive' => self::partitive($words, $i),
                'subject' => $subject,
            ];
        }

        return $claims;
    }

    /** Is the claim backed by one sentence (see the class comment)? */
    private static function supported(array $sentences, array $claim): bool
    {
        foreach ($sentences as $tokens) {
            $words = array_column($tokens, 'w');
            foreach (array_keys($words, $claim['term'], true) as $i) {
                if (! $claim['partitive'] && self::partitive($words, $i)) {
                    continue;   // "one of the last" never backs "the last"
                }
                $window = array_slice($words, $i + 1, self::WINDOW + count($claim['qualifiers']));
                foreach ($claim['qualifiers'] as $q) {
                    if (! array_intersect(self::SAME[$q] ?? [$q], $window)) {
                        continue 2;
                    }
                }
                if ($claim['subject'] && ! self::aboutSubject($tokens, $i, $claim['subject'])) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Is the term at $i about the claim's subject? Another proper name (two or more capitalized words in a row,
     * not part of the subject) between the subject — or the sentence start — and the term means the sentence
     * is about someone or something else.
     */
    private static function aboutSubject(array $tokens, int $i, array $subject): bool
    {
        $from = 1;   // the sentence's first word is capitalized anyway
        for ($k = $i - 1; $k >= 0; $k--) {
            if (in_array($tokens[$k]['w'], $subject, true)) {
                $from = $k + 1;
                break;
            }
        }
        $run = 0;
        for ($k = $from; $k < $i; $k++) {
            $isName = $tokens[$k]['cap'] && ! in_array($tokens[$k]['w'], $subject, true) && ! in_array($tokens[$k]['w'], self::STOP, true);
            $run = $isName ? $run + 1 : 0;
            if ($run >= 2) {
                return false;
            }
        }

        return true;
    }

    /** "one of the last", "among the first", "one of only": a weaker, partitive claim. */
    private static function partitive(array $words, int $i): bool
    {
        $before = implode(' ', array_slice($words, max(0, $i - 3), min(3, $i)));

        return (bool) preg_match('/(?:\b(?:one|two|three|four|five|some|several|many|few|each)\s+of(?:\s+the)?|\bamong(?:\s+the)?)$/', $before);
    }

    /** The sources' own phrase around the term ("one of the last surviving navajo code talker"), for the fix. */
    private static function sourceWording(array $sentences, string $term): ?string
    {
        foreach ($sentences as $tokens) {
            $words = array_column($tokens, 'w');
            $i = array_search($term, $words, true);
            if ($i !== false) {
                return implode(' ', array_slice($words, max(0, $i - 3), 8));
            }
        }

        return null;
    }

    /** Figures in a headline: "101", "248", "3 billion", "2,500", "40%". Years are left to the date checks. */
    private static function numbers(string $text): array
    {
        preg_match_all('/\$?(\d[\d,]*(?:\.\d+)?)\s*(%|percent|thousand|million|billion|trillion)?/i', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $n = str_replace(',', '', $x[1]);
            if (preg_match('/^(19|20)\d\d$/', $n)) {
                continue;
            }
            $out[] = trim($n . ' ' . strtolower($x[2] ?? ''));
        }

        return array_values(array_unique($out));
    }

    private static function numberIn(array $texts, string $n): bool
    {
        [$num, $mult] = array_pad(explode(' ', $n, 2), 2, '');
        $mult = $mult === '%' ? 'percent' : $mult;
        foreach ($texts as $words) {
            foreach (array_keys($words, $num, true) as $i) {
                if ($mult === '' || in_array($mult, array_slice($words, $i + 1, 2), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Sentences of word tokens: ['w' => lower-case word (plural folded, "2,500" -> "2500", "%" -> "percent"),
     * 'cap' => written with a capital letter].
     *
     * @return array<int,array<int,array{w:string,cap:bool}>>
     */
    public static function sentences(string $text): array
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/(\d),(\d{3})/', '$1$2', $text);
        $text = str_replace('%', ' percent ', $text);
        $out = [];
        foreach (preg_split('/(?<=[.!?:;])\s+|\n+/u', $text) ?: [] as $sentence) {
            preg_match_all('/[\p{L}\p{N}]+(?:\.\d+)?/u', $sentence, $m);
            $tokens = [];
            foreach ($m[0] as $w) {
                $lower = mb_strtolower($w);
                if (mb_strlen($lower) > 4 && str_ends_with($lower, 's') && ! str_ends_with($lower, 'ss') && ! is_numeric($lower)) {
                    $lower = mb_substr($lower, 0, -1);
                }
                $tokens[] = ['w' => $lower, 'cap' => (bool) preg_match('/^\p{Lu}/u', $w)];
            }
            if ($tokens) {
                $out[] = $tokens;
            }
        }

        return $out;
    }
}
