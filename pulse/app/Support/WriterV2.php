<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Writer v2 (10 Dec 2026). A review of 51 published articles averaged 5.5/10: unsupported specifics,
 * headlines and summaries that claimed more than the body, social posts and FAQs that disagreed with
 * the article. Three structural changes, switched on by the setting writer_v2 (default off until the
 * side-by-side preview test, posts:preview-writing --v1 / --v2, shows they help):
 *
 *  1. Evidence first: the writer states the newest verified development (what, when, who confirmed it,
 *     the supporting passage) BEFORE writing anything else.
 *  2. Packaging last: the JSON fields are generated in schema order, so the body comes before the
 *     headline, summary, social post and FAQs, which are written from the finished body.
 *  3. One source of truth: the social post and FAQs come from the same call as the article (they used to
 *     come from the first quick rewrite at ingest, before the research), and the fact-check reads the
 *     headline, summary and social post one at a time as a reader would.
 */
class WriterV2
{
    private static ?bool $forced = null;

    public static function enabled(): bool
    {
        return self::$forced ?? (bool) (int) Setting::get('writer_v2', '0');
    }

    /** For previews and tests: true/false forces v2 on/off for this process; null returns to the setting. */
    public static function force(?bool $on): void
    {
        self::$forced = $on;
    }

    /** The writer's OUTPUT section under v2 (the fields are generated in this order). */
    public const OUTPUT_RULES = <<<'TXT'
    FILL THE FIELDS IN ORDER. They are generated in this order on purpose: evidence first, the article next, the packaging last.
    - newest_development: BEFORE writing, the newest verified development. what: one plain sentence. when: the event date or time as the research gives it (the event, not the source's publication), or "unknown". confirmed_by: the outlet, official or document that establishes it. evidence: a short verbatim passage from the research that supports it. The body's first paragraph reports this development.
    - body: the article (see BODY below). Every name, title, number, quotation, date, weekday and place traces to the research; leave out what does not.
    - headline: written AFTER the body, from the body only. Accurate and specific, roughly 50-75 characters, sentence case, the most recent verified status (proposes / approves / completed; alleged / charged / convicted). Every number in it appears in the body. No clickbait, no question, no curiosity gap.
    - excerpt: one or two complete sentences (under 300 characters) that state the main news and make sense alone on a card or in search. Not a background sentence from the middle of the article, and not a sentence that starts with a word needing earlier context ("He", "It", "This", "At that time", "The incident"). It must not repeat the headline or the opening paragraph's sentences.
    - social_text: one or two complete sentences, under 180 characters, stating the news accurately in a natural voice. Never cut off, never more certain than the body (keep "reportedly", "alleged", "proposed"). No hashtags, URL or all caps; no emoji on stories about deaths, injuries, crime, abuse or minors, otherwise at most one.
    - faqs: two or three questions a reader would genuinely ask about THIS story, each answered ONLY with facts the body states (same numbers, dates and attribution). Never a new fact, date, name or figure, never speculation. Return [] if the body cannot support them.
    - READER TEST before you finish: read the headline alone, then the excerpt alone, then the social_text alone, and ask what a reader would believe happened. Compare who acted, what they did, the status, when, the numbers and the outcome with the research. If any of them says more than the body and the research establish, rewrite it.
    TXT;

    /** Added to the fact-checker's rules under v2: the packaging is judged as a reader meets it. */
    public const READER_TEST = <<<'TXT'
    READER TEST: read the HEADLINE alone, then the SUMMARY alone, then the SOCIAL POST (if given) alone. For each, decide what a reader who sees only that text would believe happened: who acted, what they did, its status (offered, proposed, approved, completed; alleged, charged, convicted), when, the numbers and the outcome. Compare with the sources. Flag as critical any of them that leads a reader to believe something the sources do not establish, that drops an attribution or qualifier the body keeps ("reportedly", "alleged"), or that presents an older development as new. Flag as critical a summary or social post that is cut off or is not a complete sentence.
    TXT;
}
