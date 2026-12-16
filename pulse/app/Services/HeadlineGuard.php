<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Setting;
use App\Support\EditorialLog;
use App\Support\HeadlineClaimCheck;
use Illuminate\Support\Str;

/**
 * The texts most readers see — the HEADLINE, the SOCIAL POST and the SEARCH TITLE — checked against the finished
 * article just before they go out.
 *
 * 8 Dec 2026, #172: the article said "performance improvement periods" (the time an underperforming federal worker
 * gets to improve before removal); the headline said "performance reviews", the social post "performance review
 * time", the search title "Federal Reviews". The social caption is written at ingest and the search title after
 * publication, and neither was checked against the article. A word-level code check cannot tell a changed term
 * from an ordinary headline verb (measured: it flagged 17-27 of 50 correct headlines), so one short AI call judges
 * meaning and proposes a correction; code accepts a correction only if it brings no name or number the article does
 * not have and no unsupported superlative. Without a usable correction the social post falls back to the
 * article's checked summary, the search title to the headline; a headline with no usable correction is logged for
 * an editor. Any failure leaves the texts as they were: this never holds a story.
 */
class HeadlineGuard
{
    public const FIELDS = ['title' => 'HEADLINE', 'social_text' => 'SOCIAL POST', 'meta_title' => 'SEARCH TITLE'];

    private const LIMITS = ['title' => 110, 'social_text' => 280, 'meta_title' => 60];

    /** The rule every prompt that writes these texts carries. */
    public const TERM_RULE = 'Use the article\'s own term for what happened and to whom. Never replace a specific legal, regulatory, '
        . 'technical or official term with a broader or different one, and never widen who or what it applies to '
        . '(a rule on "performance improvement periods" for underperforming workers is not about "performance reviews"; '
        . 'a detainer is not an arrest; a proposal is not a law; charged is not convicted).';

    /**
     * Review the given fields of $post against its body and excerpt; corrections are set on $post (not saved).
     *
     * @param  array<int,string>  $fields  keys of FIELDS
     * @return array<string,string> field => new value
     */
    public function review(Post $post, array $fields, ?AiClient $ai = null): array
    {
        if (! (bool) (int) Setting::get('headline_guard', '1')) {
            return [];
        }
        $texts = [];
        foreach ($fields as $f) {
            if (isset(self::FIELDS[$f]) && filled(trim((string) $post->{$f}))) {
                $texts[$f] = trim((string) $post->{$f});
            }
        }
        $article = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</p>', "</p>\n", (string) $post->body)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (! $texts || str_word_count($article) < 80) {
            return [];
        }
        $excerpt = trim(strip_tags((string) $post->excerpt));

        $system = <<<SYS
        You check the short texts readers see before the article: the HEADLINE, the SOCIAL POST and the SEARCH TITLE.
        Compare each one with the ARTICLE, which has been fact-checked. A text is wrong when it:
        - replaces the article's specific legal, regulatory, technical or official term with a broader or different
          one, or widens who or what it applies to. {$this->rule()}
        - states or implies more than the article establishes: an action that did not happen, a completed action that
          is only planned or proposed, guilt, a motive, a consequence, a figure or a superlative the article lacks;
        - contradicts the article in any fact.
        Ordinary headline verbs, shortening and paraphrase are fine when the meaning is the same.
        For each text return ok=true, or ok=false with the problem and a corrected version that keeps the same style and
        length limit and uses only facts, names and figures the article states. Never invent anything.
        SYS;
        $user = 'ARTICLE SUMMARY: ' . $excerpt . "\n\nARTICLE:\n" . Str::limit($article, 7000, '') . "\n\nTEXTS TO CHECK:\n";
        foreach ($texts as $f => $t) {
            $user .= '- ' . $f . ' (' . self::FIELDS[$f] . ', max ' . self::LIMITS[$f] . ' characters): ' . $t . "\n";
        }

        $ai ??= new AiClient;
        $data = $ai->json('headline_guard', $system, $user, [
            'checks' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'field' => ['type' => 'string', 'enum' => array_keys($texts)],
                    'ok' => ['type' => 'boolean'],
                    'problem' => ['type' => 'string'],
                    'corrected' => ['type' => 'string'],
                ],
                'required' => ['field', 'ok', 'problem', 'corrected'],
                'additionalProperties' => false,
            ]],
        ], \App\Support\AiModels::factCheck(), 120, \App\Support\AiModels::factCheckEffort());
        if (! $data) {
            return [];
        }

        $changes = [];
        $reference = $article . ' ' . $excerpt;
        foreach ((array) ($data['checks'] ?? []) as $c) {
            $f = (string) ($c['field'] ?? '');
            if (! isset($texts[$f]) || ($c['ok'] ?? true) === true || isset($changes[$f])) {
                continue;
            }
            $problem = trim((string) ($c['problem'] ?? ''));
            $fixed = trim(trim((string) ($c['corrected'] ?? '')), " \"'");
            if ($fixed !== '' && $fixed !== $texts[$f] && self::safe($fixed, $reference, self::LIMITS[$f])) {
                $changes[$f] = $fixed;
            } elseif ($f === 'social_text' && ($fallback = self::summaryCaption($excerpt))) {
                $changes[$f] = $fallback;
            } elseif ($f === 'meta_title') {
                $changes[$f] = \App\Support\MetaTitle::fit((string) ($changes['title'] ?? $post->title));
            } else {
                EditorialLog::write("Headline check #{$post->id}: the {$f} may mislead ({$problem}) and no safe correction came back — for an editor: {$texts[$f]}");

                continue;
            }
            $post->{$f} = $changes[$f];
            EditorialLog::write("Headline check #{$post->id}: {$f} corrected — {$problem} | was: {$texts[$f]} | now: {$changes[$f]}");
        }

        return $changes;
    }

    /** A correction may not bring a name, number or superlative the article does not have. */
    public static function safe(string $text, string $reference, int $limit): bool
    {
        if (mb_strlen($text) > $limit || self::placeholder($text)) {
            return false;
        }
        $ref = mb_strtolower($reference);
        // A correction is a rewording of the article: most of its words must come from it.
        preg_match_all('/\p{L}{4,}/u', mb_strtolower($text), $words);
        $found = count(array_filter($words[0], fn ($w) => str_contains($ref, $w)));
        if (count($words[0]) < 2 || $found < 0.4 * count($words[0])) {
            return false;
        }
        preg_match_all('/\d[\d,.]*/u', $text, $nums);
        foreach ($nums[0] as $n) {
            if (! str_contains($ref, rtrim($n, '.,'))) {
                return false;
            }
        }
        // Capitalized words after the first word are names or proper terms: each must be in the article.
        preg_match_all('/(?<=\s)\p{Lu}[\p{L}\'’-]{2,}/u', ' ' . preg_replace('/^\S+/u', '', $text), $names);
        foreach ($names[0] as $w) {
            $stem = mb_strtolower(preg_replace("/(['’]s|s)$/u", '', $w));
            if (mb_strlen($stem) >= 3 && ! str_contains($ref, $stem)) {
                return false;
            }
        }

        return HeadlineClaimCheck::unsupportedAbsolutes($text, $reference) === [];
    }

    /**
     * The reply's own format or a placeholder instead of a correction. 9 Dec 2026, #182: the search title went live as
     * "ok=true/false, problem: ..., corrected_version: ...", which has no number or name for safe() to catch.
     */
    public static function placeholder(string $text): bool
    {
        return (bool) preg_match('/\b(ok|problem|corrected(_version)?|field|headline|social_text|meta_title)\s*[:=]|true\s*\/\s*false|\.\.\.|…|[{}<>\[\]]/iu', $text);
    }

    /** The article's checked summary as a caption (first sentence, within the caption limit). */
    public static function summaryCaption(string $excerpt): ?string
    {
        $excerpt = trim($excerpt);
        if ($excerpt === '') {
            return null;
        }
        $first = preg_split('/(?<=[.!?])\s+(?=[A-Z"“])/u', $excerpt)[0] ?? $excerpt;

        return Str::limit($first, 200, '…');
    }

    private function rule(): string
    {
        return self::TERM_RULE;
    }
}
