<?php

namespace App\Support;

/**
 * Deterministic editorial-standards checks (no model call) on a finished draft. Publishing rules: each problem
 * goes to the fix loop as a MUST FIX and blocks publication (PublishGate::originality) until it is gone.
 *
 * 7 Dec 2026, #95 "Hochul Proposes $3B Tax Hikes to Fund Universal Child Care Expansion":
 *  - PEOPLE. The sentence introducing "Steve Fulop, CEO of the Partnership for New York City" was removed by the
 *    automatic claim remover (it misquoted him), leaving a bare "…," Fulop said. A person's first mention must give
 *    the full name, and the title when the research gives one.
 *  - POLITICAL LANGUAGE. "Republican challenger Bruce Blakeman had warned that Hochul would raise taxes to fulfill a
 *    liberal wish list" took the source outlet's loaded paraphrase into our own voice.
 *  - REPETITION. The excerpt and the opening said the same thing (see LeadCheck::excerptRepeatsLead); a paragraph
 *    that restates another paragraph adds nothing.
 *  - HEADLINES. A proposal must read as a proposal; the place belongs in the headline (scorecard signal).
 * The person and headline checks use the research package (who, quote speakers, event type, place).
 */
class EditorialStandards
{
    /** Politically loaded characterizations: acceptable only inside quotation marks, as a named speaker's words. */
    public const LOADED = [
        'liberal wish list', 'progressive wish list', 'conservative wish list', 'socialist wish list', 'leftist wish list',
        'radical left', 'radical-left', 'radical right', 'loony left', 'hard-left agenda', 'socialist agenda', 'leftist agenda',
        'woke', 'job-killing', 'job killing', 'job killer', 'job-killer', 'tax-and-spend', 'slush fund', 'boondoggle',
        'power grab', 'witch hunt', 'witch-hunt', 'cronies', 'illegals', 'illegal aliens', 'failed policies', 'pandering',
        'handouts', 'freebies', 'soaking the rich', 'soak the rich', 'fake news', 'deep state', 'globalists', 'open-borders agenda',
        'unhinged', 'lunatic', 'disastrous policies', 'extremist agenda', 'sanctuary city crowd', 'nanny state',
    ];

    /** Words in a research name that make it an organization or place, not a person. */
    private const NOT_PERSON = [
        'Department', 'State', 'States', 'City', 'County', 'University', 'College', 'School', 'Party', 'Partnership', 'Corp',
        'Inc', 'Fund', 'Post', 'Times', 'News', 'Council', 'Committee', 'Office', 'House', 'Senate', 'Assembly', 'Court',
        'Police', 'Republicans', 'Democrats', 'America', 'American', 'York', 'Jersey', 'Street', 'Wall',
        'Administration', 'Agency', 'Bureau', 'Service', 'Army', 'Navy', 'Force', 'Corps', 'Association', 'Institute',
        'Foundation', 'Company', 'Group', 'Bank', 'Board', 'Commission', 'Ministry', 'Government', 'Union', 'Nation',
        'Nations', 'Center', 'Centre', 'Hospital', 'Church', 'Club', 'Team', 'League', 'Network', 'Media', 'Press',
        'Federal', 'National', 'International', 'Kingdom', 'Republic', 'Coast', 'Guard', 'Capitol', 'Hill', 'Town', 'Village',
        'Valley', 'Muslim', 'Forum', 'Times', 'Journal', 'Airlines', 'Motors', 'Systems', 'Technologies', 'Holdings', 'Partners',
    ];

    /** Title words: when the research gives one for a person, the first mention must carry it (or its abbreviation). */
    private const TITLES = [
        'ceo' => 'ceo|chief executive', 'president' => 'president', 'director' => 'director', 'chair' => 'chair\w*',
        'chairman' => 'chair\w*', 'chairwoman' => 'chair\w*', 'governor' => 'gov\.?|governor', 'gov' => 'gov\.?|governor',
        'mayor' => 'mayor', 'senator' => 'sen\.?|senator', 'sen' => 'sen\.?|senator', 'representative' => 'rep\.?|representative|congress\w*',
        'rep' => 'rep\.?|representative|congress\w*', 'secretary' => 'sec\.?|secretary', 'spokesperson' => 'spokes\w*',
        'spokesman' => 'spokes\w*', 'spokeswoman' => 'spokes\w*', 'commissioner' => 'commissioner', 'judge' => 'judge',
        'justice' => 'justice', 'minister' => 'minister', 'chief' => 'chief', 'founder' => 'founder', 'executive' => 'executive',
        'professor' => 'professor|prof\.', 'candidate' => 'candidate|nominee|challenger', 'challenger' => 'challenger|candidate|opponent',
        'coach' => 'coach', 'speaker' => 'speaker', 'chancellor' => 'chancellor', 'superintendent' => 'superintendent',
        'sheriff' => 'sheriff', 'prosecutor' => 'prosecutor|attorney', 'economist' => 'economist', 'analyst' => 'analyst',
        'leader' => 'leader',
    ];

    /** Headline words that mark a proposal, plan or demand rather than an enacted change. */
    private const PROPOSAL_WORDS = '/\b(?:propos\w*|plans?|planned|planning|pitch\w*|seeks?|seeking|push\w*|calls? for|urg\w*|wants?|would|could|may|might|aims?|eyes?|weighs?|consider\w*|unveil\w*|floats?|bill|budget|vows?|pledg\w*|threaten\w*|asks?|requests?|introduc\w*|backs?|outlin\w*|offers?|suggest\w*|recommend\w*)\b/i';

    // ── People ────────────────────────────────────────────────────────────────

    /** Words before a name that are a title, office or descriptor, not part of the name. */
    private const NAME_PREFIX = [
        'gov', 'governor', 'mayor', 'sen', 'senator', 'rep', 'representative', 'president', 'vice', 'secretary', 'judge',
        'justice', 'dr', 'mr', 'ms', 'mrs', 'gen', 'lt', 'col', 'sgt', 'capt', 'maj', 'chief', 'commissioner', 'speaker',
        'former', 'republican', 'democratic', 'democrat', 'supreme', 'leader', 'director', 'cia', 'fbi', 'prime', 'minister',
        'deputy', 'acting', 'attorney', 'general', 'ceo', 'chairman', 'chair', 'coach', 'pope', 'king', 'queen', 'prince',
        'princess', 'sheikh', 'ayatollah', 'rabbi', 'rev', 'father', 'sir', 'dame', 'lord', 'lady', 'house', 'senate',
        'minority', 'majority', 'whip', 'israeli', 'iraqi', 'saudi', 'pakistani', 'afghan', 'thai', 'qatari', 'emirati',
        'kuwaiti', 'yemeni', 'somali', 'american', 'mexican', 'cuban', 'korean', 'african', 'opposition', 'state', 'u', 's',
    ];

    /** One word of a personal name: "Steve", "O'Brien", "al-Sharaa". */
    private const NAME_WORD = '(?:(?:Mc|Mac|O\')?[A-Z][a-z]+(?:[-\'][A-Z][a-z]+)?|(?:al|el|bin|ibn|abu|de|van|von|di|da|du|le|la)-[A-Z][a-z]+)';

    /**
     * People the research names, each with the title words the research gives for them.
     *
     * @return array<int,array{first:string,last:string,full:string,titles:array<int,string>,source:string}>
     */
    public static function people(?array $research): array
    {
        if (! $research) {
            return [];
        }
        $strings = array_merge(
            (array) ($research['event']['who'] ?? []),
            array_column((array) ($research['quotes'] ?? []), 'speaker'),
            array_column((array) ($research['claims'] ?? []), 'asserted_by'),
            array_column((array) ($research['figures'] ?? []), 'asserted_by'),
            array_column((array) ($research['appearances'] ?? []), 'person'),
        );
        $out = [];
        foreach ($strings as $string) {
            // "West Valley Muslim Association (WVMA) / Razi Mohiuddin (founder), Lubna Shaikh (executive director)"
            foreach (preg_split('~\s*(?:/|;|\),)\s*~', trim((string) $string)) ?: [] as $segment) {
                $segment = trim($segment);
                $re = '/(?<![\p{L}-])((?:' . self::NAME_WORD . '\.?\s+){0,4}' . self::NAME_WORD . ')(?![\p{L}])(\s+[A-Z][a-z]+)?/u';
                // The name is outside the parentheses; inside is the role (7 Dec, #115: "Ivy (Spagis's wife and co-founder of
                // Cats of San Bernardino)" made "San Bernardino" a person who was never introduced).
                $nameText = preg_replace('/\([^)]*\)?/', ' ', $segment);
                if ($segment === '' || ! preg_match_all($re, preg_replace('/\s+[A-Z]\.(?=\s)/', '', $nameText), $all, PREG_SET_ORDER)) {
                    continue;
                }
                $words = null;
                foreach ($all as $m) {
                    // A name followed by another capitalized word ("West Valley Muslim Association") is an organization.
                    if (! empty($m[2]) && in_array(trim($m[2]), self::NOT_PERSON, true)) {
                        continue;
                    }
                    $w = preg_split('/\s+/', trim($m[1]));
                    $prefix = fn (string $x) => in_array(mb_strtolower(rtrim($x, '.')), self::NAME_PREFIX, true) || preg_match('/^[A-Z][a-z]+(?:ian|ese|ish)$/', $x);
                    while (count($w) > 2 && $prefix($w[0])) {
                        array_shift($w);
                    }
                    if ($w && $prefix($w[0])) {
                        array_shift($w);
                    }
                    if (count($w) >= 2 && ! array_intersect($w, self::NOT_PERSON)) {
                        $words = $w;
                        break;
                    }
                }
                if (! $words) {
                    continue;
                }
                $titles = [];
                preg_match_all('/[a-z]+/', mb_strtolower($segment), $t);
                foreach ($t[0] as $w) {
                    if (isset(self::TITLES[$w])) {
                        $titles[] = $w;
                    }
                }
                $first = $words[0];
                $last = end($words);
                $key = $first . ' ' . $last;
                if (! isset($out[$key]) || (! $out[$key]['titles'] && $titles)) {
                    $out[$key] = ['first' => $first, 'last' => $last, 'full' => $key, 'name' => implode(' ', $words),
                        'titles' => array_values(array_unique($titles)), 'source' => trim((string) $string)];
                }
            }
        }

        return array_values($out);
    }

    /**
     * Code repair (no AI) for a person first mentioned by surname only: that first mention outside quotation marks
     * gets the full name the research gives ("Khamenei's studies" -> "Mojtaba Khamenei's studies"). The local writer
     * often fails to make this fix (7 Dec, #116: fact-checked "ready", then held for it). Returns the new HTML only when
     * it leaves fewer person-intro problems, else null.
     */
    public static function fullNamesAtFirstMention(string $bodyHtml, ?array $research): ?string
    {
        $problems = self::personIntroProblems($bodyHtml, $research);
        if (! $problems) {
            return null;
        }
        $html = $bodyHtml;
        $surnames = array_count_values(array_column(self::people($research), 'last'));
        foreach (self::people($research) as $p) {
            $flag = 'The first mention of "' . $p['last'] . '" gives only the surname.';
            if ($surnames[$p['last']] > 1 || ! array_filter($problems, fn ($m) => str_starts_with($m, $flag))) {
                continue;
            }
            if (($pos = self::firstUnquotedMention($html, $p['last'])) !== null) {
                $html = substr_replace($html, $p['name'] ?? $p['full'], $pos, strlen($p['last']));
            }
        }

        return $html !== $bodyHtml && count(self::personIntroProblems($html, $research)) < count($problems) ? $html : null;
    }

    /** Byte offset of the first mention of $word in the HTML that is neither inside a tag nor inside quotation marks. */
    private static function firstUnquotedMention(string $html, string $word): ?int
    {
        if (! preg_match_all('/(?<![\p{L}-])' . preg_quote($word, '/') . '(?![\p{L}])/u', $html, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($m[0] as [, $pos]) {
            $before = substr($html, 0, $pos);
            $lt = strrpos($before, '<');
            $gt = strrpos($before, '>');
            if ($lt !== false && ($gt === false || $lt > $gt)) {
                continue;   // inside a tag (an attribute or a link URL)
            }
            $start = strrpos($before, '<p');
            $para = html_entity_decode(strip_tags(substr($before, $start === false ? 0 : $start)), ENT_QUOTES | ENT_HTML5);
            if (substr_count($para, '“') > substr_count($para, '”') || substr_count($para, '"') % 2 === 1) {
                continue;   // a speaker's words
            }

            return $pos;
        }

        return null;
    }

    /**
     * Problems with how people are introduced: a first mention by surname only, or without any of the titles the
     * research gives. Text inside quotation marks is a speaker's words and is skipped.
     *
     * @return array<int,string>
     */
    public static function personIntroProblems(string $bodyHtml, ?array $research): array
    {
        $people = self::people($research);
        if (! $people || trim($bodyHtml) === '') {
            return [];
        }
        $text = self::unquoted(self::plain(preg_replace('#<p[^>]*class="[^"]*(?:correction-note|update-note)[^"]*"[^>]*>.*?</p>#is', '', $bodyHtml)));
        $sentences = ReportingCheck::sentences($text);
        $surnames = array_count_values(array_column($people, 'last'));
        $out = [];
        foreach ($people as $p) {
            if (! preg_match_all('/(?<![\p{L}-])' . preg_quote($p['last'], '/') . '(?![\p{L}])/u', $text, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            // Two people share the surname and this one's first name is not in the article: a bare surname is the other's.
            if ($surnames[$p['last']] > 1 && ! preg_match('/(?<![\p{L}])' . preg_quote($p['first'], '/') . '(?![\p{L}])/u', $text)) {
                continue;
            }
            foreach ($m[0] as [, $pos]) {
                $before = substr($text, max(0, $pos - 60), min(60, $pos));
                $withFirst = preg_match('/(?<![\p{L}])' . preg_quote($p['first'], '/') . '(?:\s+[A-Z]\.)?(?:\s+[A-Z][a-z]+)?\s+$/u', $before);
                $titleBefore = preg_match('/\b(?:Gov|Sen|Rep|Mr|Ms|Mrs|Dr|Mayor|President|Secretary|Judge|Speaker|Chief|Commissioner|Director|Leader)\.?\s+$/u', $before);
                $otherName = ! $titleBefore && preg_match('/\b[A-Z][a-z]+\s+$/u', $before);
                // Another person with this surname ("Thomas Begay" … "Ron Begay"): keep looking.
                // A bare surname shared by two people ("Esphorst said" after "Julie Esphorst") cannot be assigned: skip it too.
                if (! $withFirst && $surnames[$p['last']] > 1) {
                    continue;
                }
                if ($withFirst || $otherName) {
                    // Introduced with a full name: one of the research's titles belongs in that sentence.
                    $sentence = self::sentenceAt($sentences, $text, $pos);
                    if ($p['titles'] && $sentence !== null
                        && ! preg_match('/\b(?:' . implode('|', array_map(fn ($t) => self::TITLES[$t], $p['titles'])) . ')/i', $sentence)) {
                        $out[] = "The first mention of {$p['full']} does not say who this is: the research gives \"{$p['source']}\". "
                            . 'Give the current title or role on first reference, as the sources state it.';
                    }
                    break;
                }
                // Introduced by first name earlier ("his daughter Aubrey"): fine.
                if (preg_match('/(?<![\p{L}])' . preg_quote($p['first'], '/') . '(?![\p{L}])/u', substr($text, 0, $pos))) {
                    break;
                }
                $out[] = "The first mention of \"{$p['last']}\" gives only the surname. Introduce the person on first reference with the full name "
                    . "and current title as the sources give them (research: \"{$p['source']}\"), then use the surname alone. If you remove a "
                    . 'sentence that introduces someone, introduce them again where they next appear.';
                break;
            }
        }

        return array_values(array_unique($out));
    }

    // ── Political language ───────────────────────────────────────────────────────

    /** The first loaded political phrase used outside quotation marks, or null. */
    /**
     * FAQs are written by the first quick rewrite at ingest, before research and fact-checking, and the research writer
     * does not rewrite them (#95: an FAQ kept a total of "$7.5 billion" for parts that add up to $8.5 billion after the
     * body was corrected). An answer may only repeat what the checked body says: a money figure or percentage the body
     * does not state, a total that does not add up, or loaded language in our own voice is a problem.
     *
     * @param  array<int,array{question?:string,answer?:string}>  $faqs
     * @return array<int,string> FAQ index => problem
     */
    public static function faqProblems(array $faqs, string $bodyHtml): array
    {
        $body = self::plain($bodyHtml);
        $bodyMoney = array_map('strval', ReportingCheck::money($body));
        preg_match_all('/\b\d+(?:\.\d+)?\s?(?:%|percent\b)/i', $body, $pm);
        $bodyPct = array_map(fn ($x) => (float) $x, $pm[0]);
        $out = [];
        foreach (array_values($faqs) as $i => $faq) {
            $answer = (string) ($faq['answer'] ?? '');
            $text = ((string) ($faq['question'] ?? '')) . ' ' . $answer;
            $missing = array_diff(array_map('strval', ReportingCheck::money($text)), $bodyMoney);
            preg_match_all('/\b\d+(?:\.\d+)?\s?(?:%|percent\b)/i', $text, $fm);
            $missingPct = array_diff(array_map(fn ($x) => (float) $x, $fm[0]), $bodyPct);
            if (ReportingCheck::arithmeticProblem($answer)) {
                $out[$i] = 'FAQ ' . ($i + 1) . ' states a total that its own parts do not add up to.';
            } elseif ($missing || $missingPct) {
                $out[$i] = 'FAQ ' . ($i + 1) . ' gives a figure the article does not state; answers may only repeat checked facts from the article.';
            } elseif ($phrase = self::loadedLanguage($answer)) {
                $out[$i] = 'FAQ ' . ($i + 1) . " uses the loaded phrase \"{$phrase}\" in our own voice.";
            }
        }

        return $out;
    }

    /** The FAQs without the ones faqProblems() rejects (null when none remain). */
    public static function checkedFaqs(?array $faqs, string $bodyHtml): ?array
    {
        $faqs = array_values((array) $faqs);
        $bad = self::faqProblems($faqs, $bodyHtml);
        $kept = array_values(array_diff_key($faqs, $bad));

        return $kept ?: null;
    }

    public static function loadedLanguage(string $text): ?string
    {
        $plain = ' ' . mb_strtolower(self::unquoted(self::plain($text))) . ' ';
        foreach (self::LOADED as $phrase) {
            if (preg_match('/(?<![\p{L}-])' . preg_quote($phrase, '/') . '(?![\p{L}-])/u', $plain)) {
                return $phrase;
            }
        }

        return null;
    }

    // ── Repetition ─────────────────────────────────────────────────────────────

    /**
     * Two paragraphs where most of the shorter one's content words are already in the other: it adds nothing.
     *
     * @return array{0:string,1:string}|null
     */
    public static function repeatedParagraph(string $bodyHtml): ?array
    {
        $bodyHtml = (string) preg_replace('#<p[^>]*class="[^"]*(?:correction-note|update-note)[^"]*"[^>]*>.*?</p>#is', '', $bodyHtml);
        preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $bodyHtml, $m);
        $paras = array_values(array_filter(array_map(fn ($p) => trim(self::plain($p)), $m[1] ?? []), fn ($p) => count(self::words($p)) >= 15));
        for ($i = 0; $i < count($paras); $i++) {
            for ($j = $i + 1; $j < count($paras); $j++) {
                [$a, $b] = count(self::words($paras[$i])) <= count(self::words($paras[$j])) ? [$paras[$i], $paras[$j]] : [$paras[$j], $paras[$i]];
                $wa = self::words($a);
                // Paragraphs that differ in a figure or numbered label state different facts.
                if (self::digits($a) !== self::digits($b)) {
                    continue;
                }
                if (count(array_intersect($wa, self::words($b))) / count($wa) >= 0.75) {
                    return [$paras[$i], $paras[$j]];
                }
            }
        }

        return null;
    }

    // ── Headlines ──────────────────────────────────────────────────────────────

    /** A headline that presents a proposal or plan as done, or null. */
    public static function headlineProposalProblem(string $title, ?array $research): ?string
    {
        $type = mb_strtolower((string) ($research['event']['event_type'] ?? ''));
        if (! preg_match('/\b(?:propos\w*|plan|plans|bill|budget proposal)\b/', $type) || preg_match(self::PROPOSAL_WORDS, $title)) {
            return null;
        }

        return 'The research describes this as a proposal or plan ("' . trim((string) ($research['event']['event_type'] ?? '')) . '"), but the headline reads as if '
            . 'it already happened. Say "proposes", "plans", "seeks" or "would" in the headline; never present a proposal as approved or in effect.';
    }

    /** The place the research names that the headline leaves out, or null (scorecard signal, not a block). */
    public static function headlineMissingPlace(string $title, ?array $research): ?string
    {
        $where = trim((string) preg_replace('/\(.*$/s', '', (string) ($research['event']['where'] ?? '')));
        if ($where === '' || ! preg_match_all('/\b[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*\b/', $where, $m)) {
            return null;
        }
        $generic = ['State', 'City', 'County', 'The', 'University', 'Capitol', 'Downtown', 'Near', 'In'];
        $abbr = ['New York' => 'NY|N\.Y\.|NYC|New York', 'California' => 'Calif\.?|California|CA', 'Washington' => 'Washington|DC|D\.C\.', 'United States' => 'U\.?S\.?|US|America'];
        foreach ($m[0] as $place) {
            $place = trim(implode(' ', array_diff(explode(' ', $place), $generic)));
            if ($place === '') {
                continue;
            }
            $re = $abbr[$place] ?? preg_quote($place, '/');
            if (preg_match('/\b(?:' . $re . ')\b/', $title)) {
                return null;
            }
        }

        // Report the broadest part ("Simi Valley, California" → "California").
        $parts = array_values(array_filter(array_map('trim', explode(',', $where))));

        return end($parts) ?: $where;
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** Tokens containing a digit, sorted: the figures a text carries. */
    private static function digits(string $text): array
    {
        preg_match_all('/\S*\d\S*/u', mb_strtolower($text), $m);
        $t = array_map(fn ($x) => trim($x, '.,;:!?"“”()'), $m[0]);
        sort($t);

        return $t;
    }

    private static function sentenceAt(array $sentences, string $text, int $pos): ?string
    {
        $cursor = 0;
        foreach ($sentences as $s) {
            $at = strpos($text, $s, $cursor);
            if ($at === false) {
                continue;
            }
            if ($pos >= $at && $pos < $at + strlen($s)) {
                return $s;
            }
            $cursor = $at + strlen($s);
        }

        return null;
    }

    /**
     * Sentences of plain text, not split after an abbreviation ("Nov. 1, 2026", "Gov. Kathy Hochul", "U.S.
     * officials"). 8 Dec 2026: the summary of #162 became "1, 2026, while wearing full uniform..." when a split
     * after "Nov." took the second half of a sentence.
     *
     * @return array<int,string>
     */
    public static function sentences(string $text): array
    {
        $abbr = 'Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec|Mr|Mrs|Ms|Dr|Gov|Sen|Rep|Gen|Lt|Col|Sgt|Capt|Cmdr|Adm|Maj|Cpl|'
            . 'St|Ft|Mt|Jr|Sr|No|Inc|Co|Corp|Ltd|vs|Prof|Rev|Hon|Det|Insp|Supt|Atty|Ave|Blvd';
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        // Protect the dot of an abbreviation, a single capital initial ("John F. Kennedy") and dotted acronyms ("U.S.").
        $text = preg_replace('/\b(' . $abbr . ')\.(?=\s)/u', "$1\u{2024}", $text);
        $text = preg_replace('/(?<=\b[A-Z])\.(?=\s+[A-Z])/u', "\u{2024}", $text);
        $text = preg_replace_callback('/\b(?:[A-Z]\.){2,}/u', fn ($m) => str_replace('.', "\u{2024}", $m[0]), $text);
        $parts = preg_split('/(?<=[.!?]|[.!?]["\x{201D}])\s+(?=["\x{201C}]?[A-Z0-9])/u', $text) ?: [];

        return array_values(array_filter(array_map(fn ($s) => trim(str_replace("\u{2024}", '.', $s)), $parts), 'strlen'));
    }

    /** Is this text a complete sentence (not a fragment that starts or ends mid-sentence)? */
    public static function isFragment(string $text): bool
    {
        $t = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // Starts mid-sentence (lowercase, punctuation, "1, 2026, while...") or stops on a connecting word ("...arrested on").
        return $t !== '' && (preg_match('/^[\p{Ll},;:.)\]-]/u', $t) || preg_match('/^\d{1,4}(?:st|nd|rd|th)?,\s/u', $t)
            || preg_match('/\b(?:the|a|an|of|on|in|at|to|and|or|but|with|for|by|from|as|that)$/iu', $t));
    }

    /**
     * Research-process language that leaked into public text (10 Dec 2026: "according to Source 4",
     * "(Source 4) or ... (Source 1)", "one account notes", "according to the research"). Returns the match.
     */
    public static function internalNote(string $text): ?string
    {
        $t = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $patterns = [
            '/\b(?:Source|Packet)s?\s+\d+(?:\s*(?:,|and|&)\s*\d+)*\b/u',
            '/according to (?:the )?(?:research(?: package)?|packets?|supplied (?:reporting|research|sources)|available reporting|source excerpts?)\b/iu',
            '/\b(?:one|another|a second) (?:account|summary|source) (?:notes|says|states|does not|doesn\'t)\b/iu',
            '/\b(?:research package|evidence packet|source packet|reporting_gaps|needs_reporting)\b/iu',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $t, $m)) {
                return trim($m[0]);
            }
        }

        return null;
    }

    /**
     * A summary that only makes sense after earlier text (10 Dec 2026: "At that time, the board allowed him to
     * remain employed...", "The incident occurred Tuesday afternoon..."): on a card or in search it says nothing.
     */
    public static function excerptNeedsContext(?string $excerpt): bool
    {
        $t = trim(html_entity_decode(strip_tags((string) $excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $t !== '' && (bool) preg_match('/^(?:At that time|At the time|However|But|And|Also|Meanwhile|In addition|Additionally|Still|Instead'
            . '|He|She|They|It|His|Her|Their|Its|These|Those'
            . '|The (?:incident|attack|shooting|move|decision|lawsuit|suit|board|statement|report|case|ruling|announcement|change|measure))\b/u', $t);
    }

    /** Why a social post cannot go out as written (cut off, a bare abbreviation like "Gov."), or null when it is fine. */
    public static function socialTextProblem(?string $text): ?string
    {
        $t = trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($t === '') {
            return 'empty';
        }
        if (mb_strlen($t) < 40) {
            return 'too short to state the news';
        }
        if (preg_match('/\b(?:the|a|an|of|on|in|at|to|and|or|but|with|for|by|from|as|that|after|before)$/iu', $t)) {
            return 'cut off mid-sentence';
        }
        if (self::isFragment($t)) {
            return 'starts mid-sentence';
        }

        return null;
    }

    /** A social post as the writer returned it, or "" when it cannot go out (Publisher then writes a new one). */
    public static function cleanSocial(string $text): string
    {
        $t = ArticleSanitizer::cleanText(trim(strip_tags($text), " \t\n\r\0\x0B\"'"));

        return self::socialTextProblem($t) === null && mb_strlen($t) <= 280 ? $t : '';
    }

    /** The first whole sentence(s) of a text that fit in $max characters, never cut mid-word ("" when none fits). */
    public static function sentencesWithin(string $text, int $max): string
    {
        $out = '';
        foreach (self::sentences(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) as $s) {
            $next = trim($out . ' ' . $s);
            if (mb_strlen($next) > $max) {
                break;
            }
            $out = $next;
        }

        return $out;
    }

    public static function plain(string $html): string
    {
        return ReportingCheck::plain(preg_replace('/<h[1-6][^>]*>.*?<\/h[1-6]>/is', "\n", $html));
    }

    /** Text with quotations blanked out: what is left is our own voice. */
    public static function unquoted(string $text): string
    {
        return (string) preg_replace('/“[^”]*”|"[^"\n]*"/u', ' ', $text);
    }

    /** @return array<int,string> distinct content words, with title abbreviations folded */
    public static function words(string $text): array
    {
        static $stop = null;
        $stop ??= array_flip(['the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'at', 'for', 'with', 'by', 'as', 'is', 'was', 'were', 'be', 'that',
            'this', 'it', 'its', 'from', 'said', 'says', 'she', 'he', 'they', 'her', 'his', 'their', 'has', 'have', 'had', 'will', 'would', 'which', 'who']);
        $fold = ['gov' => 'governor', 'sen' => 'senator', 'rep' => 'representative', 'govs' => 'governors'];
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $m);
        $w = array_map(fn ($x) => $fold[$x] ?? $x, $m[0]);

        return array_values(array_unique(array_filter($w, fn ($x) => ! isset($stop[$x]) && mb_strlen($x) > 1)));
    }
}
