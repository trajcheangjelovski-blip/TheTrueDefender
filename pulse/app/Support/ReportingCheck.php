<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Deterministic reporting checks (no model call) for three kinds of error that reached a published article.
 *
 * 7 Dec 2026, #92 "Texas A&M Military Leader Retires After Failing to Report Assault Claim" (source: New York Post):
 * 1. WEEKDAYS. The Post wrote that the cadet spoke to it "on Sunday"; our article said the Post's report was
 *    "published Sunday". It was published on Monday, Dec. 7. A weekday belongs to the event the source attaches
 *    it to. The writer prompt already said so; the model moved it anyway, and the AI fact-check missed it.
 * 2. LEGAL CONCLUSIONS. The Post: "knowingly failing to report … is a criminal offense and grounds for mandatory
 *    termination", and the university found the failure was "unknowing". Our opening sentence called that finding
 *    one "that contradicts state law requiring mandatory termination", and the excerpt said "despite state law
 *    mandating termination". Dropping "knowingly" turned reporting into an accusation that the university broke
 *    the law (Texas Education Code 51.255: only a knowing failure is an offense; termination follows an offense).
 * 3. FRESHNESS. An incident months or years older than the report must be dated in the opening, so an old event
 *    is never read as new.
 *
 * Findings have the same shape as the other verifiers' and join the fact-check, so the existing fix loop
 * rewrites the sentence; an unfixed finding blocks publication. The claim is the article's own sentence, so
 * FlaggedClaimRemover can remove it as a last resort.
 */
class ReportingCheck
{
    private const DAYS = 'Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday';

    /** "Black Friday", "Super Tuesday", "Easter Sunday"…: a named day, not a weekday reference. */
    private const NAMED_DAY = '/\b(?:Black|Cyber|Good|Easter|Palm|Ash|Holy|Maundy|Bloody|Fat|Giving|Super|Shrove|Orthodox|Pentecost|Trinity|Small Business)\s+$/i';

    /** Words that make a sentence about the law. */
    private const LAW = '/\b(?:laws?|statutes?|legally|legislation|regulations?|ordinances?)\b|\b[A-Z][a-z]+ Code\b/';

    /** What a law punishes or imposes. */
    private const PENALTY = '/\b(?:terminat\w*|fired|firing|dismiss\w*|offen[cs]es?|crimes?|criminal\w*|felon\w*|misdemeanou?rs?|penalt\w*|punish\w*|prison|jail|fined|fines)\b/i';

    /** The conditions that limit a legal rule (the mental state or intent it requires). */
    private const CONDITION = '/\b(?:knowing(?:ly)?|intentional(?:ly)?|intent|willful(?:ly)?|wilful(?:ly)?|reckless(?:ly)?|negligen(?:t|tly|ce)|purposely|deliberately|maliciously|with malice)\b/i';

    /** A legal conclusion: someone broke, violated, contradicted or defied the law. */
    private const ILLEGAL = '/\b(?<key>violat\w*|breach\w*|contradict\w*|contraven\w*|def(?:y|ies|ied|ying|iance)|flout\w*|circumvent\w*)\b[^.;:]{0,50}?(?:\b(?:laws?|statutes?|regulations?|rules?|requirements?|mandates?)\b|\b[A-Z][a-z]+ Code\b)'
        . '|\b(?<key2>illegal(?:ly)?|unlawful(?:ly)?|in violation of|against the law)\b'
        . '|\b(?<key3>(?:broke|breaks|breaking|broken)\s+(?:the\s+|a\s+|state\s+|federal\s+)*laws?)\b'
        . '|\b(?<key4>despite\s+(?:\w+\s+){0,2}?(?:laws?|statutes?|legal requirements?)\b)/i';

    /** Words that make a sentence someone else's claim, a charge or a ruling, not our own conclusion. */
    private const ATTRIBUTED = '/\b(?:said|says|say|told|alleg(?:e|es|ed|edly|ing)|accus(?:e|es|ed|ing)|according to|claim(?:ed|ing)|claims? that|argu(?:e|es|ed|ing)|contend(?:s|ed|ing)?|lawsuit|complaint|charged|indict(?:ed|ment)|court|judge|ruled|jury|convicted|pleaded|prosecutors?|critics|whether)\b/i';

    private const MONTHS = [
        1 => 'January|Jan\.?', 2 => 'February|Feb\.?', 3 => 'March|Mar\.?', 4 => 'April|Apr\.?', 5 => 'May', 6 => 'June|Jun\.?',
        7 => 'July|Jul\.?', 8 => 'August|Aug\.?', 9 => 'September|Sept?\.?', 10 => 'October|Oct\.?', 11 => 'November|Nov\.?', 12 => 'December|Dec\.?',
    ];

    /** An incident this many days older than the newest report must be dated in the opening. */
    public const OLD_EVENT_DAYS = 60;

    /**
     * @param array<int,array{text?:string,published_at?:?string}> $sources
     * @return array<int,array{claim:string,problem:string,severity:string,fix:string}>
     */
    public static function findings(string $title, string $bodyHtml, array $sources, string $excerpt = '', ?array $research = null): array
    {
        $evidence = [];
        foreach ($sources as $s) {
            array_push($evidence, ...self::sentences(self::plain((string) ($s['text'] ?? ''))));
        }
        if (! $evidence) {
            return [];
        }

        return array_merge(
            self::weekdays($bodyHtml, $sources, $evidence),
            self::legal($title, $bodyHtml, $excerpt, $evidence),
            self::freshness($bodyHtml, $research, $sources),
            self::figureDiscrepancy($bodyHtml, $research),
            ($bad = self::arithmeticProblem($bodyHtml)) ? [[
                'claim' => $bad,
                'problem' => 'The article presents money figures whose parts do not add up to the total it states.',
                'severity' => 'critical',
                'fix' => 'State each total exactly as a named source gives it and list only the parts that source names; do not add or combine figures yourself.',
            ]] : [],
        );
    }

    // ── 4. Money figures presented as differing ─────────────────────────────────────

    /** "a slightly different total", "the figures differ", "discrepancy"… */
    private const DISCREPANCY = '/\b(?:(?:slightly|somewhat|significantly)\s+)?(?:different|higher|lower|smaller|larger)\s+(?:total|figure|number|amount|estimate|tally|sum)s?\b|\bdiscrepanc\w*|\bconflicting\s+(?:figures?|totals?|numbers?|estimates?|amounts?)|\b(?:figures?|totals?|numbers?|estimates?|amounts?)\s+(?:differ|vary|varies|conflict)\w*/i';

    /**
     * #95 (7 Dec): the article said Fingerlakes1 and VINnews put the total at "at least $8.5 billion" and "The New York
     * Post reported a slightly different total of $7.5 billion". The research desk had reconciled them ($4.5B existing +
     * $3B new taxes = $7.5B; the governor's office adds the initial $1B from Wall Street revenue: $8.5B). An article
     * must explain how money figures relate; a discrepancy nobody has explained goes to an editor.
     */
    private static function figureDiscrepancy(string $bodyHtml, ?array $research): array
    {
        $out = [];
        foreach (self::sentences(self::plain($bodyHtml)) as $sentence) {
            if (! preg_match(self::DISCREPANCY, $sentence) || ! ($amounts = self::money($sentence))) {
                continue;
            }
            $resolution = null;
            foreach ((array) ($research['reconciled'] ?? []) as $r) {
                $text = ($r['discrepancy'] ?? '') . ' ' . ($r['resolution'] ?? '');
                if (array_intersect(array_map('strval', $amounts), array_map('strval', self::money($text)))) {
                    $resolution = trim((string) ($r['resolution'] ?? ''));
                    break;
                }
            }
            $out[] = [
                'claim' => $sentence,
                'problem' => 'The article presents money figures as differing without explaining how they relate'
                    . ($resolution ? ". The research reconciled them: {$resolution}" : ', and the research does not reconcile them.'),
                'severity' => 'critical',
                'fix' => $resolution
                    ? 'Explain in plain words what each figure includes (existing spending, new revenue, one-time money, the total, the period) and lead with the figure the official source gives; do not call them different totals.'
                    : '',   // unexplained: needs an editor
            ];
        }

        return $out;
    }

    /**
     * #95 FAQ (7 Dec): "$3 billion from new tax hikes, $1 billion from Wall Street revenue surges, and $4.5 billion in
     * existing annual spending, totaling $7.5 billion" - the parts add up to $8.5 billion. A sentence that names parts
     * and then a total ("totaling", "a total of", "combined", "adds up to") must add up. Hedged totals ("at least",
     * "more than", "about") allow the matching direction; anything else allows only rounding. Only parts that add up to
     * MORE than the stated total are an error: a sentence may name some parts in words ("the new tax revenue") or leave
     * one out, which can only make the real total larger. Asides in parentheses or between dashes are not parts.
     * Correction and update notes quote the old figures and are not checked. Returns the sentence.
     */
    public static function arithmeticProblem(string $text): ?string
    {
        $text = (string) preg_replace('#<p[^>]*class="[^"]*(?:correction-note|update-note)[^"]*"[^>]*>.*?</p>#is', '', $text);
        foreach (self::sentences(self::plain($text)) as $original) {
            $sentence = (string) preg_replace(['/\([^)]*\)/', '/\s?[—–]\s?[^—–]*[—–]\s?/u', '/\s--\s[^-]*\s--\s/'], ' ', $original);
            // "the $7.5 billion and $8.5 billion totals" names two totals; it does not add anything up.
            if (! preg_match('/\b(?:total(?:ing|ling)?(?!s)|(?:a|the) combined|combined (?:total|with)|altogether|adds? up to|bringing (?:it|the total) to)\b/i', $sentence, $kw, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $parts = self::money(substr($sentence, 0, $kw[0][1]), false);
            $after = substr($sentence, $kw[0][1]);
            $totals = self::money($after, false);
            // "Combined with X and Y, the total would be Z": the parts may follow the keyword.
            if (count($parts) < 2 && count($totals) >= 3 && stripos($kw[0][0], 'combined with') === 0) {
                $parts = array_slice($totals, 0, -1);
                $totals = array_slice($totals, -1);
            }
            if (count($parts) < 2 || count($totals) !== 1) {
                continue;
            }
            $sum = array_sum($parts);
            $total = $totals[0];
            $hedge = preg_match('/\b(at least|more than|over|upward of|in excess of)\s+\$/i', $after) ? 'min'
                : (preg_match('/\b(up to|less than|under|no more than)\s+\$/i', $after) ? 'max'
                : (preg_match('/\b(about|around|roughly|nearly|almost|approximately|some|close to)\s+\$/i', $after) ? 'approx' : 'exact'));
            $tolerance = match ($hedge) {
                'min' => null,        // "at least $X": larger parts are consistent, smaller ones may leave parts unnamed
                'approx' => 0.1,
                default => 0.02,
            };
            if ($tolerance !== null && $sum > $total * (1 + $tolerance)) {
                return $original;
            }
        }

        return null;
    }

    /** @return array<int,float> money amounts in a text, in dollars (distinct values unless $unique is false) */
    public static function money(string $text, bool $unique = true): array
    {
        preg_match_all('/\$\s?(\d[\d,]*(?:\.\d+)?)\s*(trillion|billion|million|thousand|[TBMK]\b)?/i', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $mult = match (mb_strtolower($x[2] ?? '')) {
                'trillion', 't' => 1e12, 'billion', 'b' => 1e9, 'million', 'm' => 1e6, 'thousand', 'k' => 1e3, default => 1,
            };
            $out[] = round((float) str_replace(',', '', $x[1]) * $mult);
        }

        return $unique ? array_values(array_unique($out)) : $out;
    }

    /**
     * Problems in a short text (an SEO meta title or description) measured against the article itself:
     * a legal conclusion the article does not draw, or a legal rule without the condition the article gives.
     *
     * @return array<int,string>
     */
    public static function metaProblems(string $text, string $referenceText): array
    {
        $ref = self::sentences(self::plain($referenceText));
        $text = trim(self::plain($text));
        if ($text === '' || ! $ref) {
            return [];
        }
        if ($phrase = self::unsupportedIllegality($text, $ref)) {
            return [$phrase];
        }
        if (self::droppedCondition($text, self::legalConditions($ref))) {
            return ['a legal rule without its condition'];
        }

        return [];
    }

    // ── 1. Weekdays ────────────────────────────────────────────────────────────────

    private static function weekdays(string $bodyHtml, array $sources, array $evidence): array
    {
        $tz = config('app.display_timezone', 'America/New_York');
        $published = [];   // weekday => "Monday, Dec. 7" for every source's publication date
        $newest = null;
        foreach ($sources as $s) {
            if ($d = self::parseDate($s['published_at'] ?? null)) {
                $local = $d->copy()->setTimezone($tz);
                $published[$local->format('l')] = $local->format('l, M. j');
                $newest = ! $newest || $local->gt($newest) ? $local : $newest;
            }
        }
        $sourceText = implode(' ', $evidence);
        $out = [];
        foreach (self::sentences(self::plain($bodyHtml)) as $sentence) {
            if (! preg_match_all('/\b(' . self::DAYS . ')\b/', $sentence, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[1] as [$day, $pos]) {
                if (preg_match(self::NAMED_DAY, substr($sentence, 0, $pos))) {
                    continue;
                }
                // A weekday printed next to a date: plain calendar arithmetic.
                if ($wrong = self::weekdayDateMismatch(substr($sentence, $pos + strlen($day)), $day, $newest)) {
                    $out[] = [
                        'claim' => $sentence,
                        'problem' => "The article pairs \"{$day}\" with {$wrong['date']}, but {$wrong['date']} was a {$wrong['actual']}.",
                        'severity' => 'critical',
                        'fix' => 'Use the weekday and date exactly as a source gives them for this event, or give only the date.',
                    ];

                    continue;
                }
                $where = self::sourceSentenceWith($evidence, $day);
                if ($where === null) {
                    $out[] = [
                        'claim' => $sentence,
                        'problem' => "The article says \"{$day}\", but no source names that weekday. A weekday may not be worked out from a date or moved from another event.",
                        'severity' => 'critical',
                        'fix' => 'Remove the weekday, or use the date or the exact wording a source uses for this event.',
                    ];

                    continue;
                }
                // "published Sunday": the weekday must be the day a source was actually published.
                if ($published && ! isset($published[$day]) && preg_match('/\bpublished\b[^.;]{0,40}?\b(?:on\s+)?' . $day . '\b/i', $sentence)) {
                    $out[] = [
                        'claim' => $sentence,
                        'problem' => "The article says the report was published \"{$day}\", but the source was published " . implode(' / ', array_unique($published))
                            . ". In the source, \"{$day}\" belongs to a different event: \"" . self::clip($where) . '"',
                        'severity' => 'critical',
                        'fix' => "Keep \"{$day}\" with the event the source attaches it to. Give the report's publication only as its date, or leave it out.",
                    ];
                }
            }
        }

        return $out;
    }

    /** @return array{date:string,actual:string}|null */
    private static function weekdayDateMismatch(string $after, string $day, ?Carbon $newest): ?array
    {
        $months = implode('|', array_map(fn ($m) => "(?:{$m})", self::MONTHS));
        if (! preg_match('/^\s*,?\s*\(?\s*(' . $months . ')\s+(\d{1,2})\b(?:,?\s+(\d{4}))?/i', $after, $m)) {
            return null;
        }
        $month = self::monthNumber($m[1]);
        $dayNum = (int) $m[2];
        $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) ($newest ?? now())->format('Y');
        if (! $month || ! checkdate($month, $dayNum, $year)) {
            return null;
        }
        // No year printed: a date more than about six months after the newest report belongs to the year before.
        if (empty($m[3]) && $newest && Carbon::create($year, $month, $dayNum)->gt($newest->copy()->addDays(200))) {
            $year--;
        }
        $actual = Carbon::create($year, $month, $dayNum)->format('l');

        return strcasecmp($actual, $day) === 0 ? null : ['date' => Carbon::create($year, $month, $dayNum)->format('M. j, Y'), 'actual' => $actual];
    }

    // ── 2. Legal conclusions and conditions ───────────────────────────────────────────

    private static function legal(string $title, string $bodyHtml, string $excerpt, array $evidence): array
    {
        $conditions = self::legalConditions($evidence);
        $texts = [];
        foreach (['headline' => $title, 'excerpt' => $excerpt] as $where => $t) {
            if (trim($t) !== '') {
                $texts[] = [$where, trim(self::plain($t))];
            }
        }
        foreach (self::sentences(self::plain($bodyHtml)) as $s) {
            $texts[] = ['article', $s];
        }
        $out = [];
        foreach ($texts as [$where, $sentence]) {
            if ($phrase = self::unsupportedIllegality($sentence, $evidence)) {
                $out[] = [
                    'claim' => $sentence,
                    'problem' => "The {$where} says \"{$phrase}\": a legal conclusion in our own voice that no source states. Saying a person or institution broke, violated, contradicted or defied a law requires a court, regulator, prosecutor or official finding, attributed.",
                    'severity' => 'critical',
                    'fix' => 'Report only what the sources say: what the law requires (with every condition the source gives) and what was actually found or alleged, attributed. Do not conclude that anyone broke the law.',
                ];

                continue;
            }
            if ($c = self::droppedCondition($sentence, $conditions)) {
                $out[] = [
                    'claim' => $sentence,
                    'problem' => "The {$where} states what the law imposes without the condition the source gives (\"" . implode('", "', $c['conditions']) . '"). The source: "' . self::clip($c['sentence']) . '"',
                    'severity' => 'critical',
                    'fix' => 'Keep the legal condition (for example "knowingly") wherever the law is described, or describe the law exactly as the source does, attributed. A failure the source does not call knowing must not be presented as breaking that law.',
                ];
            }
        }

        return $out;
    }

    /** The legal-conclusion phrase in $sentence that no evidence sentence supports, or null. */
    private static function unsupportedIllegality(string $sentence, array $evidence): ?string
    {
        if (! preg_match(self::ILLEGAL, $sentence, $m) || preg_match(self::ATTRIBUTED, $sentence)) {
            return null;
        }
        $phrase = trim($m[0]);
        $key = mb_strtolower(trim(($m['key'] ?? '') ?: (($m['key2'] ?? '') ?: (($m['key3'] ?? '') ?: ($m['key4'] ?? '')))));
        $stem = match (true) {
            str_starts_with($key, 'despite') => 'despite\b[^.;]{0,30}\b(?:laws?|statutes?|legal)',
            str_starts_with($key, 'broke') || str_starts_with($key, 'break') => '(?:broke|breaks|breaking|broken)\s+(?:the\s+|a\s+|state\s+|federal\s+)*laws?',
            str_starts_with($key, 'in violation') => 'in violation of',
            str_starts_with($key, 'against the law') => 'against the law',
            str_starts_with($key, 'illegal') => 'illegal',
            str_starts_with($key, 'unlawful') => 'unlawful',
            str_starts_with($key, 'def') => 'def(?:y|ies|ied|ying|iance)',
            default => preg_quote(mb_substr($key, 0, 6), '/'),
        };
        $needsLaw = ! in_array($stem, ['illegal', 'unlawful'], true);
        foreach ($evidence as $s) {
            if (preg_match('/\b' . $stem . '/i', $s) && (! $needsLaw || preg_match('/\b(?:laws?|statutes?|legally|legislation|regulations?|ordinances?|rules?|requirements?|mandates?|code)\b/i', $s))) {
                return null;
            }
        }

        return $phrase;
    }

    /** Evidence sentences that state a legal rule with its condition: [sentence, conditions, penalties]. */
    private static function legalConditions(array $evidence): array
    {
        $out = [];
        foreach ($evidence as $s) {
            if (preg_match(self::LAW, $s) && preg_match(self::PENALTY, $s) && preg_match_all(self::CONDITION, $s, $c)) {
                $out[] = ['sentence' => $s, 'conditions' => array_values(array_unique(array_map('mb_strtolower', $c[0]))), 'penalties' => self::penalties($s)];
            }
        }

        return $out;
    }

    private static function droppedCondition(string $sentence, array $conditions): ?array
    {
        if (! $conditions || ! preg_match(self::LAW, $sentence) || ! preg_match(self::PENALTY, $sentence) || preg_match(self::CONDITION, $sentence)) {
            return null;
        }
        $mine = self::penalties($sentence);
        foreach ($conditions as $c) {
            if (array_intersect($mine, $c['penalties'])) {
                return $c;
            }
        }

        return null;
    }

    /** @return array<int,string> canonical penalty kinds in a sentence */
    private static function penalties(string $s): array
    {
        preg_match_all(self::PENALTY, $s, $m);

        return array_values(array_unique(array_map(fn ($w) => match (true) {
            (bool) preg_match('/^(?:terminat|fir|dismiss)/i', $w) => 'termination',
            (bool) preg_match('/^(?:offen|crim|felon|misdemean)/i', $w) => 'offense',
            (bool) preg_match('/^(?:prison|jail)/i', $w) => 'prison',
            (bool) preg_match('/^fine/i', $w) => 'fine',
            default => 'penalty',
        }, $m[0])));
    }

    // ── 3. Old events newly reported ────────────────────────────────────────────────

    private static function freshness(string $bodyHtml, ?array $research, array $sources): array
    {
        $event = self::parseDate($research['event']['event_date'] ?? null);
        $newest = null;
        foreach ($sources as $s) {
            if (($d = self::parseDate($s['published_at'] ?? null)) && (! $newest || $d->gt($newest))) {
                $newest = $d;
            }
        }
        if (! $event || ! $newest || ($newest->getTimestamp() - $event->getTimestamp()) / 86400 < self::OLD_EVENT_DAYS) {
            return [];
        }
        // The research model sometimes returns a date no packet states (#92: "2025-12-31" from "last month").
        // Only a date the sources themselves give is used to judge the opening.
        $text = implode(' ', array_map(fn ($s) => self::plain((string) ($s['text'] ?? '')), $sources));
        $month = self::MONTHS[(int) $event->format('n')];
        if (! preg_match('/\b(?:' . $month . ')\s+(?:\d{1,2},?\s+)?' . $event->format('Y') . '\b/i', $text) && ! str_contains($text, $event->format('Y-m-d'))) {
            return [];
        }
        $paragraphs = array_values(array_filter(array_map(fn ($p) => trim(self::plain($p)), preg_split('~</p>~i', $bodyHtml) ?: [])));
        $opening = implode(' ', array_slice($paragraphs, 0, 2));
        if ($opening === '' || self::dated($opening, (int) $event->format('Y'), (int) $newest->format('Y'))) {
            return [];
        }

        return [[
            'claim' => $paragraphs[0],
            'problem' => 'The underlying event dates from ' . $event->format('F Y') . ', but the report is from ' . $newest->format('F j, Y')
                . ': the first two paragraphs never say when it happened, so readers can take an old event for a new one.',
            'severity' => 'critical',
            'fix' => 'In the first or second paragraph, say when the underlying event happened ("in ' . $event->format('F Y')
                . '") and what is new now (the latest development and who reported it, with its date).',
        ]];
    }

    private static function dated(string $opening, int $eventYear, int $reportYear): bool
    {
        if (preg_match_all('/\b(19\d{2}|20\d{2})\b/', $opening, $m)) {
            foreach ($m[1] as $y) {
                if ((int) $y < $reportYear || ((int) $y === $eventYear)) {
                    return true;
                }
            }
        }
        if ($eventYear === $reportYear && preg_match('/\b(?:' . implode('|', self::MONTHS) . ')\b/', $opening)) {
            return true;
        }

        return (bool) preg_match('/\b(?:last year|years? ago|months? ago|(?:months?|years?|a year) (?:later|after|earlier|before)|earlier this year|since (?:19|20)\d{2})\b/i', $opening);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private static function sourceSentenceWith(array $evidence, string $word): ?string
    {
        foreach ($evidence as $s) {
            if (preg_match('/\b' . $word . '\b/', $s)) {
                return $s;
            }
        }

        return null;
    }

    private static function monthNumber(string $name): ?int
    {
        foreach (self::MONTHS as $n => $re) {
            if (preg_match('/^(?:' . $re . ')$/i', trim($name))) {
                return $n;
            }
        }

        return null;
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}/', trim($value))) {
            return null;
        }
        try {
            return Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function plain(string $html): string
    {
        $text = str_ireplace(['</p>', '</h2>', '</h3>', '</li>', '<br>', '<br/>', '<br />'], ["</p>\n", "</h2>\n", "</h3>\n", "</li>\n", "\n", "\n", "\n"], $html);

        return trim(preg_replace('/[ \t]+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Sentences, not broken after abbreviations ("Lt. Col.", "U.S.", "Dec. 7").
     *
     * @return array<int,string>
     */
    public static function sentences(string $text): array
    {
        $out = [];
        foreach (preg_split('/\n+/', $text) ?: [] as $line) {
            $buf = '';
            foreach (preg_split('/(?<=[.!?]|[.!?]["”’\'])\s+/u', trim($line)) ?: [] as $part) {
                $buf = $buf === '' ? $part : $buf . ' ' . $part;
                if (preg_match('/(?:\b(?:Mr|Mrs|Ms|Dr|Lt|Col|Gen|Sgt|Capt|Maj|Rep|Sen|Gov|St|Jr|Sr|No|Jan|Feb|Mar|Apr|Aug|Sept|Sep|Oct|Nov|Dec|vs|Inc|Co|Corp|Ft|Mt)|\b[A-Z])\.$/u', $buf)) {
                    continue;
                }
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
            }
            if (trim($buf) !== '') {
                $out[] = trim($buf);
            }
        }

        return $out;
    }

    private static function clip(string $s): string
    {
        return mb_strlen($s) > 220 ? mb_substr($s, 0, 217) . '…' : $s;
    }
}
