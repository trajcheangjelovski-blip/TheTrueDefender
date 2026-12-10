<?php

namespace App\Support;

/** Free, deterministic checks on a draft against its evidence packets (no model calls). */
class DraftCheck
{
    private const MONTH = '(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sept?(?:ember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\.?';

    /** Month-day dates written in the article that no packet states (e.g. a vote date inferred from a publication date). */
    public static function unsupportedDates(string $bodyHtml, array $packets): array
    {
        $body = html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $evidence = html_entity_decode(implode("\n", array_map(fn ($p) => ($p['text'] ?? '') . ' ' . ($p['published_at'] ?? '') . ' ' . ($p['modified_at'] ?? ''), $packets)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $known = self::dates($evidence);
        $out = [];
        foreach (self::dates($body) as $key => $label) {
            if (! isset($known[$key])) {
                $out[] = $label;
            }
        }

        return array_values($out);
    }

    private const WEEKDAY = '(Mon(?:day)?|Tue(?:s|sday)?|Wed(?:nesday)?|Thu(?:rs|rsday)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?)\\.?';

    /**
     * Weekday + date pairs that do not match the real calendar, e.g. "Tuesday, December 2"
     * when Dec. 2, 2026 was a Wednesday. Without a written year, the year that puts the
     * date closest to $ref is used. Pure arithmetic: no evidence or model needed.
     *
     * @return array<int,string> messages like 'Tuesday, December 2 (Dec. 2, 2026 is a Wednesday)'
     */
    public static function wrongWeekdays(string $html, ?\DateTimeInterface $ref = null): array
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ref = \Illuminate\Support\Carbon::instance($ref ?? now())->setTimezone(DateContext::timezone())->startOfDay();
        $w = self::WEEKDAY;
        $m = self::MONTH;
        $out = [];
        // "Tuesday, December 2", "Tuesday (Dec. 2)", "Tuesday Dec. 2, 2026", "Tuesday, 2 December"
        preg_match_all("/\\b{$w},?\\s*\\(?\\s*(?:{$m}\\s+(\\d{1,2})|(\\d{1,2})\\s+{$m})(?:st|nd|rd|th)?\\b(?:,?\\s+(20\\d\\d))?/iu", $text, $all, PREG_SET_ORDER);
        foreach ($all as $x) {
            $monthName = ($x[2] ?? '') !== '' ? $x[2] : ($x[5] ?? '');
            $day = (int) (($x[3] ?? '') !== '' ? $x[3] : ($x[4] ?? 0));
            $month = (int) date('n', strtotime('1 ' . substr($monthName, 0, 3) . ' 2000'));
            if (! $month || $day < 1 || $day > 31) {
                continue;
            }
            $date = null;
            if (! empty($x[6])) {
                $date = checkdate($month, $day, (int) $x[6]) ? \Illuminate\Support\Carbon::create((int) $x[6], $month, $day, 0, 0, 0, DateContext::timezone()) : null;
            } else {
                foreach ([$ref->year - 1, $ref->year, $ref->year + 1] as $y) {
                    if (! checkdate($month, $day, $y)) {
                        continue;
                    }
                    $c = \Illuminate\Support\Carbon::create($y, $month, $day, 0, 0, 0, DateContext::timezone());
                    if (! $date || abs($c->diffInDays($ref, false)) < abs($date->diffInDays($ref, false))) {
                        $date = $c;
                    }
                }
            }
            if (! $date) {
                continue;
            }
            $written = strtolower(substr($x[1], 0, 3));
            if ($written !== strtolower($date->format('D'))) {
                $out[] = trim($x[0]) . ' (' . $date->format('M. j, Y') . ' is a ' . $date->format('l') . ')';
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Age in days of the NEWEST dated source, or null when no source has a date.
     * A story whose newest source is a week old is not news (an Oct. 31 story ran as new on Dec. 7).
     */
    public static function newestSourceAgeDays(array $packets, ?\DateTimeInterface $ref = null): ?float
    {
        $newest = null;
        foreach ($packets as $p) {
            foreach (array_filter([$p['published_at'] ?? null, $p['modified_at'] ?? null]) as $raw) {
                $t = strtotime((string) $raw);
                if ($t !== false && ($newest === null || $t > $newest)) {
                    $newest = $t;
                }
            }
        }

        return $newest === null ? null : (($ref ?? now())->getTimestamp() - $newest) / 86400;
    }

    /** Packets with a URL exist but the article links to none of them (the policy asks for the exact source beside each claim). */
    public static function missingLinks(string $bodyHtml, array $packets): bool
    {
        return count(array_filter(array_column($packets, 'url'))) > 0 && ! preg_match('/<a\s[^>]*href=/i', $bodyHtml);
    }

    /** @return array<string,string> "mon-day" => as written */
    private static function dates(string $text): array
    {
        $found = [];
        $m = self::MONTH;
        preg_match_all("/\b{$m}\s+(\d{1,2})(?:st|nd|rd|th)?\b(?!\d)/i", $text, $a, PREG_SET_ORDER);
        foreach ($a as $x) {
            $found[strtolower(substr($x[1], 0, 3)) . '-' . (int) $x[2]] = trim($x[0]);
        }
        preg_match_all("/\b(\d{1,2})(?:st|nd|rd|th)?\s+{$m}\b/i", $text, $b, PREG_SET_ORDER);
        foreach ($b as $x) {
            $found[strtolower(substr($x[2], 0, 3)) . '-' . (int) $x[1]] = trim($x[0]);
        }
        // ISO dates in metadata
        preg_match_all('/\b20\d\d-(\d\d)-(\d\d)/', $text, $c, PREG_SET_ORDER);
        foreach ($c as $x) {
            $found[strtolower(date('M', mktime(0, 0, 0, (int) $x[1], 1))) . '-' . (int) $x[2]] = $x[0];
        }

        return $found;
    }
}
