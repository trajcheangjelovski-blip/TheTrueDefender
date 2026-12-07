<?php

namespace App\Support;

/**
 * Publishing-rule problems fixed in code, without the AI (8 Dec). The local writer often fails to make these small
 * fixes in its one fix pass, and a fact-checked story was then held for good after ~5 AI calls (7 Dec: #112 stock
 * phrase, #114 ending, #116 surname only). Each repair only removes or completes text the article already has:
 *
 *   person-intro*         first mention by surname only -> the research's full name (EditorialStandards)
 *   stock-phrase          "according to reports citing ARD" -> "according to ARD" (the named source stays)
 *   ending rules          a last paragraph that repeats the opening, brings in an unrelated development or ends
 *                         on background is dropped, when the article stays at its length floor
 *
 * A repair is kept only when it removes at least one problem and adds none; the article never drops under the floor
 * (or, if it was already under, never gets shorter).
 */
class WordingRepair
{
    private const ENDING_RULES = ['ending-repeats-opening', 'unrelated-ending', 'background-ending'];

    /**
     * @param  array{headline?:string, excerpt?:string, body:string}  $draft
     * @param  callable(array):array<string,string>  $wordingOf  the publishing-rule problems of a draft (PublishGate::originality)
     * @return array|null the repaired draft, or null when nothing could be repaired
     */
    public static function apply(array $draft, callable $wordingOf, int $floor = 0, ?array $research = null): ?array
    {
        $wording = $wordingOf($draft);
        if (! $wording) {
            return null;
        }
        $changed = false;
        foreach (self::steps($research) as $step) {
            $body = $step((string) $draft['body'], $wording);
            if ($body === null || $body === $draft['body']) {
                continue;
            }
            $try = ['body' => $body] + $draft;
            $after = $wordingOf($try);
            $before = self::words((string) $draft['body']);
            $now = self::words($body);
            $longEnough = $floor <= 0 || $now >= $floor || $now >= $before;
            if (array_diff_key($wording, $after) && ! array_diff_key($after, $wording) && $longEnough) {
                $draft = $try;
                $wording = $after;
                $changed = true;
            }
            if (! $wording) {
                break;
            }
        }

        return $changed ? $draft : null;
    }

    /** @return array<int,callable(string,array):?string> */
    private static function steps(?array $research): array
    {
        return [
            fn (string $body, array $w) => self::has($w, 'person-intro') ? EditorialStandards::fullNamesAtFirstMention($body, $research) : null,
            fn (string $body, array $w) => isset($w['stock-phrase']) ? self::namedReports($body) : null,
            fn (string $body, array $w) => array_intersect_key($w, array_flip(self::ENDING_RULES)) ? self::withoutLastParagraph($body) : null,
        ];
    }

    /** "according to reports citing ARD and WDR" -> "according to ARD and WDR": the source is named, the filler goes. */
    public static function namedReports(string $body): ?string
    {
        $out = preg_replace('/\b(according to|as reported by)\s+(?:(?:news|media|press)\s+)?reports\s+(?:citing|by|from|in)\s+/i', '$1 ', $body);

        return $out === $body ? null : $out;
    }

    /**
     * The body without its last article paragraph (correction and update notes stay), and without a heading left
     * hanging at the end. Null when that would leave fewer than three paragraphs.
     */
    public static function withoutLastParagraph(string $body): ?string
    {
        if (! preg_match_all('#<(p|h2|h3)\b[^>]*>.*?</\1>#is', $body, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return null;
        }
        $isNote = fn (string $block) => (bool) preg_match('#^<p[^>]*class="[^"]*(?:correction-note|update-note|related-inline)#i', $block);
        $paras = array_values(array_filter($m, fn ($b) => strtolower($b[1][0]) === 'p' && ! $isNote($b[0][0])));
        if (count($paras) < 4) {
            return null;
        }
        $last = end($paras);
        $cut = [[$last[0][1], strlen($last[0][0])]];
        // A heading directly before the dropped paragraph would now head nothing.
        foreach ($m as $i => $block) {
            if ($block[0][1] === $last[0][1] && $i > 0 && in_array(strtolower($m[$i - 1][1][0]), ['h2', 'h3'], true)) {
                $cut[] = [$m[$i - 1][0][1], strlen($m[$i - 1][0][0])];
            }
        }
        usort($cut, fn ($a, $b) => $b[0] <=> $a[0]);
        foreach ($cut as [$at, $len]) {
            $body = substr_replace($body, '', $at, $len);
        }

        return trim($body);
    }

    private static function has(array $wording, string $prefix): bool
    {
        foreach (array_keys($wording) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function words(string $html): int
    {
        return str_word_count(strip_tags($html));
    }
}
