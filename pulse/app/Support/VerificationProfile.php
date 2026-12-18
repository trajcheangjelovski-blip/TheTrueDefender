<?php

namespace App\Support;

/**
 * Article-specific safeguards. A classification is a reason to investigate, not
 * proof that any claim is true. Mandatory reviews cannot silently fall back.
 */
final class VerificationProfile
{
    public static function types(array $draft): array
    {
        $text = self::plain(implode(' ', array_map(fn ($v) => is_string($v) ? $v : '', $draft)));
        $types = [];
        if (preg_match('/\b(?:ban(?:s|ned|ning)?|prohibit\w*|regulation|rulemaking|law|legislation|standard)\b/i', $text)
            && preg_match('/\b(?:effective|takes? effect|will take effect|go(?:es)? into effect|implementation|enforcement|phase[ -]?out|regulatory approval|emergency (?:rule|ban|regulation)|prohibits?|signed into law|enacted)\b/i', $text)) {
            $types[] = 'regulatory_status';
        }
        if (preg_match('/\b(?:court|judge|ruling|injunction|verdict|appeal|lawsuit|sentenc\w*)\b/i', $text)) {
            $types[] = 'court';
        }
        if (preg_match('/\b(?:forecast|weather|storm|hurricane|flood|snow|heat advisory|wind advisory|surf advisory|king tides)\b/i', $text)) {
            $types[] = 'weather';
        }
        if (preg_match('/\b(?:election|ballot|polling|candidate|congress|senate|president|governor|administration)\b/i', $text)) {
            $types[] = 'politics';
        }
        if (preg_match('/\b(?:inflation|tariff|revenue|earnings|budget|stock market|interest rate|billion|million)\b/i', $text)) {
            $types[] = 'finance';
        }
        if (preg_match('/\b(?:arrested|charged|suspect|indict\w*|alleg\w*|convicted|investigation)\b/i', $text)) {
            $types[] = 'crime';
        }
        if (preg_match('/\b(?:disease|health risk|public health|outbreak|vaccine|drug approval|recall|safety warning)\b/i', $text)) {
            $types[] = 'health_safety';
        }

        return $types;
    }

    /** A high-consequence legal implementation claim needs primary evidence and two reviews. */
    public static function mandatory(array $draft): bool
    {
        return in_array('regulatory_status', self::types($draft), true);
    }

    public static function guidance(array $draft): array
    {
        $rules = [
            'regulatory_status' => 'Read the actual regulation, bill, agency notice, or order. Separate proposal, vote/adoption, signature, remaining approvals, filing, effective date, and each enforcement/compliance deadline. Verify the exact scope, covered activities, exclusions and threshold (inclusive versus exclusive). Never infer a calendar effective date from a vote or an unfilled date placeholder. Do not imply existing ownership or sales are prohibited unless expressly stated. Prefer the latest official text over news paraphrases.',
            'court' => 'Check jurisdiction, actual order, temporary versus final ruling, charges versus conviction, appeal and procedural status. Attribute disputed allegations.',
            'weather' => 'Check official forecast issuance, valid dates, area, warning versus watch/advisory, and preserve probabilities and forecast uncertainty in every field.',
            'politics' => 'Check current office, identities, event date, official votes/results, planned versus completed action and attribution.',
            'finance' => 'Check currency, units, percentage versus percentage points, fiscal period, actual versus forecast, and the underlying official release.',
            'crime' => 'Separate suspicion, allegation, arrest, charge, conviction and sentencing; preserve attribution, identity and jurisdiction.',
            'health_safety' => 'Verify official public-health or safety guidance, the population and exposure involved, reported versus confirmed numbers, and risk versus established causation.',
        ];

        return array_intersect_key($rules, array_flip(self::types($draft)));
    }

    public static function request(array $draft): array
    {
        $headline = self::plain((string) ($draft['headline'] ?? ''));

        return [
            'query' => mb_substr($headline, 0, 125).' official regulation effective date scope implementation',
            'reason' => 'Mandatory independent primary-source check of regulatory status and deadlines',
            'claim' => mb_substr($headline, 0, 175).' rule effective date, compliance deadlines and scope',
            'preferred_source_type' => 'official',
            'date_range' => 'any',
        ];
    }

    public static function official(array $source): bool
    {
        $host = strtolower((string) parse_url((string) ($source['url'] ?? ''), PHP_URL_HOST));

        return (bool) preg_match('/(?:^|\.)(?:gov|mil)$/D', $host);
    }

    /** Reject a generic government homepage or unrelated document as evidence. */
    public static function primarySources(array $evidence, array $draft): array
    {
        $headline = mb_strtolower(self::plain((string) ($draft['headline'] ?? '')));
        preg_match_all('/[a-z]{4,}/', $headline, $m);
        $terms = array_diff(array_unique($m[0]), ['first', 'state', 'becomes', 'would', 'could', 'after', 'over', 'with', 'from', 'that', 'this', 'news', 'linked', 'approves', 'approved', 'against', 'related']);
        $terms = array_values($terms);

        return array_values(array_filter($evidence, function ($source) use ($terms) {
            if (! self::official($source)) {
                return false;
            }
            $text = mb_strtolower((string) ($source['title'] ?? '').' '.(string) ($source['text'] ?? ''));
            $matches = count(array_filter($terms, fn ($term) => str_contains($text, $term)));

            return $matches >= min(2, max(1, count($terms))) && str_word_count($text) >= 60;
        }));
    }

    /**
     * Narrow deterministic checks for common errors that a general model may miss.
     * A conflict is a hold, not a guessed replacement. The model still verifies all claims.
     */
    public static function findings(array $draft, array $evidence): array
    {
        if (! self::mandatory($draft)) {
            return [];
        }
        $primary = self::primarySources($evidence, $draft);
        if (! $primary) {
            return [['claim' => 'Regulatory status', 'problem' => 'No relevant readable official regulatory evidence']];
        }
        $official = self::plain(implode("\n", array_column($primary, 'text')));
        $article = self::plain(implode(' ', array_map(fn ($f) => (string) ($draft[$f] ?? ''), ['headline', 'excerpt', 'body', 'social_text', 'meta_title', 'meta_description'])));
        $findings = [];
        // An explicit inclusive material threshold is not interchangeable with "more than".
        // Restrict to the same substance and numeric value to avoid unrelated statistical figures.
        preg_match_all('/\b(\d+(?:\.\d+)?)\s*(?:%|percent)\s+or\s+more\s+(?:of\s+)?(crystalline silica)\b/i', $official, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            preg_match_all('/\b(?:more than|over|greater than)\s+(\d+(?:\.\d+)?)\s*(?:%|percent)\s+(?:of\s+)?crystalline silica\b/i', $article, $claims, PREG_SET_ORDER);
            foreach ($claims as $claim) {
                if ((float) $claim[1] === (float) $row[1]) {
                    $findings[] = ['claim' => $claim[0], 'problem' => 'Official material threshold includes the boundary value; article excludes it'];
                }
            }
        }
        // Do not allow a definite specific effective date based on a proposed document's unfilled placeholder.
        if (preg_match('/\bINSERT\s+EFFECTIVE\s+DATE\b/i', $official)) {
            preg_match_all('/\b(?:effective|takes?\s+effect(?:\s+on)?|will\s+take\s+effect(?:\s+on)?)\s+((?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\.?\s+\d{1,2}(?:,\s*\d{4})?)/i', $article, $dates, PREG_SET_ORDER);
            foreach ($dates as $date) {
                $parsed = strtotime($date[1]);
                if ($parsed === false) {
                    continue;
                }
                $variants = [date('F j', $parsed), date('M j', $parsed), date('M. j', $parsed)];
                if (! array_filter($variants, fn ($variant) => stripos($official, $variant) !== false)) {
                    $findings[] = ['claim' => $date[0], 'problem' => 'Specific effective date is not present in official evidence with an unfilled date placeholder'];
                }
            }
        }

        return array_values(array_unique($findings, SORT_REGULAR));
    }

    private static function plain(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)) ?? '');
    }
}
