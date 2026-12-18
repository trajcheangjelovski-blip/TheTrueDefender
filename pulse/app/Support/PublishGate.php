<?php

namespace App\Support;

use App\Models\Post;
use App\Models\Setting;

/**
 * The new content model's publish bar, in one place. A post may only go live if
 * it clears every rule here — this is what makes "multi-source, substantial,
 * genuinely-added-value" structural rather than aspirational, and what keeps the
 * site out of AdSense "low value content" territory going forward.
 *
 * Thresholds are admin-tunable Settings so you can tighten them over time:
 *   min_sources_to_publish (default 3) — distinct sources required
 *   min_publish_words      (default 600) — body length floor
 *
 * Makes no external calls.
 */
class PublishGate
{
    private const AI_TELLS = [
        'the new report says', 'the new report adds', 'the report says', 'the report adds',
        'the report also says', 'according to the report', 'the article says', 'the source article',
    ];

    /**
     * Wording and style rules a fact-checked ("ready") story publishes with instead of waiting (8 Dec 2026: 13 stories
     * in a day were researched, written and fact-checked - 5 to 15 AI calls each - then held only for rules like these).
     * Code repairs what it can before publishing (EditorialPipeline::repairHeld); what is left is kept on the post
     * (research_package.wording_notes, admin filter "Published with wording to polish") for an editor. Setting
     * wording_blocks_publish = 1 makes them block again. Facts, sources, age, length, the lead, FAQs, figures, links,
     * loaded language, opinion in news and fabricated outreach always block.
     */
    public const SOFT_RULES = ['headline-echo', 'excerpt-repeats-lead', 'excerpt-restates-headline', 'background-ending',
        'unrelated-ending', 'ending-repeats-opening', 'near-duplicate-sentence', 'repeated-sentence', 'repeated-paragraph',
        'reused-sentence', 'generic-heading', 'stock-phrase', 'take-overlap', 'person-intro', 'rhetorical-question'];

    private const OUTREACH = [
        'did not respond to a request for comment', 'did not respond to requests for comment',
        'did not immediately respond to a request for comment', 'we reached out', 'we contacted',
        'told the true defender', 'in a statement to the true defender',
    ];

    /**
     * Reasons this post fails the publish bar. Empty array = it may publish.
     *
     * @return array<string,string> reason-key => human message
     */
    public static function failures(Post $post, ?int $minSourcesOverride = null): array
    {
        $minSources = $minSourcesOverride ?? (int) Setting::get('min_sources_to_publish', 3);
        $minWords = self::minWords($post->story_type, (bool) $post->is_breaking);

        $fails = [];

        // Independent fact-check (EditorialPipeline / FactChecker): a news story
        // goes live only when its verdict is "ready". Opinion columns are checked
        // by opinions:generate before they are created.
        if (! self::isOpinion($post) && $post->review_status !== 'ready') {
            $fails['not-verified'] = 'Not verified by the independent fact-check (status: ' . ($post->review_status ?: 'not checked') . ').';
        }
        // Never turn a skipped or incomplete mandatory verification into a local-only approval.
        $report = (array) ($post->research_package['openai_editor'] ?? []);
        $draft = ['headline' => (string) $post->title, 'excerpt' => (string) $post->excerpt, 'body' => (string) $post->body];
        if (! self::isOpinion($post) && EditorSettings::enabled()
            && (VerificationProfile::mandatory($draft) || ! empty($report['mandatory_verification']))
            && (empty($report['mandatory_verification']) || empty($report['final_review'])
                || (int) ($report['calls'] ?? 0) < 2 || ! in_array($report['outcome'] ?? null, ['approved', 'corrected'], true))) {
            $fails['regulatory-verification'] = 'Regulatory claims require primary evidence and a completed independent second review.';
        }
        if (! empty($post->fact_check['unverified'])) {
            $fails['unverified-claims'] = 'Unverified factual claims require editorial research before publication.';
        }

        $sources = self::distinctSourceCount($post);

        // A fact-checked story may fall a little short (publish_words_tolerance_pct, default 5%):
        // 590 of 600 words is not a thin article, and padding it would not make it better.
        $words = str_word_count(strip_tags((string) $post->body));
        $floor = $post->review_status === 'ready' ? self::toleratedWords($minWords) : $minWords;
        $need = $minWords;
        // A fact-checked story with two or more independent sources is complete at min_verified_words (default 500;
        // 8 Dec 2026: four checked stories of 518-575 words were held as "thin"). Lower story-type floors stay.
        if ($post->review_status === 'ready' && $sources >= 2 && ($verified = max(1, (int) Setting::get('min_verified_words', 500))) < $floor) {
            $floor = $need = $verified;
        }
        if ($words < $floor) {
            $fails['thin'] = "Body is {$words} words; needs at least {$need}.";
        }

        // A single-source story the source policy approved (official record, an established
        // outlet's attributed report, or an editor's approval) needs only that one source.
        if ($sources < $minSources && ! ($sources >= 1 && SourcePolicy::approved($post))) {
            $fails['single-source'] = "Only {$sources} distinct source(s); needs at least {$minSources}.";
        }

        $plain = mb_strtolower(strip_tags((string) $post->body));
        foreach (self::AI_TELLS as $n) {
            if (str_contains($plain, $n)) {
                $fails['ai-tell'] = 'Body contains a single-source "the report says" tell.';
                break;
            }
        }
        if (self::impliesOutreach($plain)) {
            $fails['outreach'] = 'Body implies first-hand outreach this newsroom does not do.';
        }
        if (ArticleSanitizer::hasPlaceholder($post->body) || ArticleSanitizer::hasPlaceholder($post->excerpt)) {
            $fails['placeholder'] = 'Leftover template/placeholder token in the text.';
        }
        if ($stale = self::staleness($post)) {
            $fails['stale'] = $stale;
        }

        return self::blockingWording($fails + self::originality($post), $post->review_status === 'ready');
    }

    /** Is this gate rule a wording rule (SOFT_RULES; "person-intro-1" is "person-intro")? */
    public static function isSoft(string $key): bool
    {
        return in_array(preg_replace('/-\d+$/', '', $key), self::SOFT_RULES, true);
    }

    public static function wordingBlocks(): bool
    {
        return (bool) (int) Setting::get('wording_blocks_publish', '0');
    }

    /** The failures that still block: a fact-checked ("ready") story is not held for wording rules alone. */
    public static function blockingWording(array $fails, bool $ready): array
    {
        return $ready && ! self::wordingBlocks()
            ? array_filter($fails, fn ($k) => ! self::isSoft((string) $k), ARRAY_FILTER_USE_KEY)
            : $fails;
    }

    /** The wording rules a ready story publishes with (kept for an editor); [] when wording still blocks. */
    public static function wordingNotes(Post $post): array
    {
        if ($post->review_status !== 'ready' || self::wordingBlocks()) {
            return [];
        }

        return array_filter(self::originality($post), fn ($k) => self::isSoft((string) $k), ARRAY_FILTER_USE_KEY);
    }

    /** The word floor a fact-checked story must reach: $minWords less the tolerance. */
    public static function toleratedWords(int $minWords): int
    {
        $pct = max(0, min(20, (int) Setting::get('publish_words_tolerance_pct', 5)));

        return (int) ceil($minWords * (100 - $pct) / 100);
    }

    /**
     * The word floor for a story type — one rule for ingest and publishing.
     * Editorial policy: length follows the story — a tight breaking report is
     * better than a padded one, so short story types get a lower floor than
     * min_publish_words. A story flagged breaking gets the breaking floor
     * whatever structure the writer labeled it ("crime", "political", …).
     */
    public static function minWords(?string $storyType, bool $breaking = false): int
    {
        $min = (int) Setting::get('min_publish_words', 600);

        return match (true) {
            $breaking, $storyType === 'breaking' => min($min, 350),
            in_array($storyType, ['crime', 'human_interest'], true) => min($min, 400),
            default => $min,
        };
    }

    /**
     * The structural rules for a story published straight from ingest (it has
     * no research packet or fact-check yet): no switched-off section, no opinion
     * section in news, no placeholder, not stale. Empty array = may publish.
     *
     * @return array<string,string>
     */
    public static function ingestFailures(Post $post): array
    {
        $fails = [];
        if (! ArticleSections::sourcesEnabled() && PublicSourceSections::hasSection($post->body)) {
            $fails['public-source-section'] = PublicSourceSections::MESSAGE;
        }
        if ($found = ArticleSections::found($post->body, self::isOpinion($post))) {
            $fails['disabled-section'] = ArticleSections::message($found);
        }
        if (! self::isOpinion($post) && ($label = self::opinionSection((string) $post->body))) {
            $fails['opinion-in-news'] = 'News article contains an opinion section ("' . $label . '").';
        }
        if (ArticleSanitizer::hasPlaceholder($post->body) || ArticleSanitizer::hasPlaceholder($post->excerpt)) {
            $fails['placeholder'] = 'Leftover template/placeholder token in the text.';
        }
        if ($stale = self::staleness($post)) {
            $fails['stale'] = $stale;
        }

        return $fails;
    }

    /**
     * Too old to publish? Measured from when the ORIGINAL outlet published
     * (posts.source_published_at), against max_publish_age_hours (default 6).
     * Posts without a source date (manual, opinion) are not judged here.
     */
    public static function staleness(Post $post): ?string
    {
        $max = self::maxAgeHours(\App\Models\Category::whereKey($post->category_id)->value('slug'));
        $published = $post->source_published_at;
        if ($max <= 0 || ! $published) {
            return null;
        }
        $hours = $published->diffInMinutes(now()) / 60;

        return $hours > $max
            ? sprintf('Stale: the source published this %.1fh ago (limit %sh).', $hours, rtrim(rtrim(number_format($max, 1), '0'), '.'))
            : null;
    }

    /** How long a source stays publishable: max_publish_age_hours (default 6); Story of Hope, days. */
    public static function maxAgeHours(?string $categorySlug): float
    {
        return \App\Services\ResearchAnalyst::isHumanInterest($categorySlug)
            ? \App\Services\ResearchAnalyst::HUMAN_INTEREST_DAYS * 24
            : (float) Setting::get('max_publish_age_hours', 6);
    }

    /**
     * Checked BEFORE any AI work on a story: a source that will be past the age limit by the
     * time the story is written (story_work_minutes, default 30) can never be published, so
     * researching and writing it only keeps fresh stories waiting (#65 on 6 Dec: 7h old when
     * writing began, 17 min of AI time, then rejected as stale). Null = fresh enough.
     */
    public static function tooOldToStart(?\DateTimeInterface $sourcePublishedAt, ?string $categorySlug): ?string
    {
        $max = self::maxAgeHours($categorySlug);
        if ($max <= 0 || ! $sourcePublishedAt) {
            return null;
        }
        $work = max(0, (int) Setting::get('story_work_minutes', 30));
        $hours = \Illuminate\Support\Carbon::instance($sourcePublishedAt)->diffInMinutes(now()) / 60;

        return $hours + $work / 60 > $max
            ? sprintf('too old: the source is %.1fh old and would pass the %sh limit before the story is written', $hours, rtrim(rtrim(number_format($max, 1), '0'), '.'))
            : null;
    }

    /** An opinion-section heading (any level, or a bold label) in a body, else null. */
    private static function opinionSection(string $body): ?string
    {
        if (preg_match('~<h[1-6][^>]*>\s*(Our Take|Analysis|Opinion|Editorial)\s*:?\s*</h[1-6]>~i', $body, $m)
            || preg_match('~<(?:p|div)[^>]*>\s*<(?:strong|b)>\s*(Our Take|Analysis|Opinion|Editorial)\s*:?\s*</(?:strong|b)>~i', $body, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Originality checks on their own (no source/length rules) — used by failures()
     * and by single-author pieces like opinion columns. Empty array = original.
     *
     * @return array<string,string>
     */
    public static function originality(Post $post): array
    {
        $fails = [];
        if (! ArticleSections::sourcesEnabled() && PublicSourceSections::hasSection($post->body)) {
            $fails['public-source-section'] = PublicSourceSections::MESSAGE;
        }
        if ($found = ArticleSections::found($post->body, self::isOpinion($post))) {
            $fails['disabled-section'] = ArticleSections::message($found);
        }
        if (! self::isOpinion($post) && ($lead = LeadCheck::missingLead((string) $post->body))) {
            $fails['lead-missing'] = $lead . ' Open with a full lead paragraph that names who or what the story is about and the news. '
                . 'Never delete the opening paragraph to fix another rule.';
        }
        $sentences = self::sentences((string) $post->body);
        if ($sentences && self::echoesHeadline((string) $post->title, $sentences[0])) {
            $fails['headline-echo'] = 'First sentence restates the headline.';
        }
        if (LeadCheck::excerptRepeatsLead($post->excerpt, (string) $post->body)) {
            $fails['excerpt-repeats-lead'] = 'The excerpt and the opening paragraph repeat nearly the same sentences. Keep the central fact in both if needed, '
                . 'but open the article with a different verified detail or the next development instead of restating the excerpt.';
        }
        if (! self::isOpinion($post) && ($ending = LeadCheck::backgroundEnding((string) $post->body))) {
            $fails['background-ending'] = 'The article ends on incidental background ("' . mb_substr($ending, 0, 90) . '…"). End on the latest verified '
                . 'development, a verified follow-up or next step, or another relevant verified detail from the research instead.';
        }
        if (filled($post->excerpt) && EditorialStandards::isFragment((string) $post->excerpt)) {
            $fails['excerpt-fragment'] = 'The summary is not a complete sentence ("' . mb_substr(trim(strip_tags((string) $post->excerpt)), 0, 60)
                . '…"). Write it as one or two complete sentences with the central verified fact.';
        } elseif (filled($post->excerpt) && EditorialStandards::excerptNeedsContext((string) $post->excerpt)) {
            // Same key: EditorialPipeline::excerptFromBody repairs it in code from the article's own sentences.
            $fails['excerpt-fragment'] = 'The summary only makes sense after earlier text ("' . mb_substr(trim(strip_tags((string) $post->excerpt)), 0, 60)
                . '…"). It must state the main news on its own, on a card or in search.';
        }
        // Research-process language in public text (10 Dec 2026: "according to Source 4", "(Source 1)").
        if ($note = EditorialStandards::internalNote($post->title . "\n" . $post->excerpt . "\n" . $post->body)) {
            $fails['internal-note'] = 'The text contains research-process language ("' . $note . '"). Name the actual outlet, official or '
                . 'document instead; never refer to sources by number, packets, summaries or "the research".';
        }
        if (LeadCheck::excerptRestatesHeadline($post->excerpt, (string) $post->title)) {
            $fails['excerpt-restates-headline'] = 'The excerpt restates the headline. State the most important verified fact instead.';
        }
        if ($dups = LeadCheck::nearDuplicateSentences((string) $post->body)) {
            $fails['near-duplicate-sentence'] = 'Two sentences say nearly the same thing ("' . mb_substr($dups[0][0], 0, 70) . '…"). Keep one and use the space for a new verified fact.';
        }
        if (! self::isOpinion($post) && ($unrelated = LeadCheck::unrelatedEnding((string) $post->title, (string) $post->body))) {
            $fails['unrelated-ending'] = 'The last paragraph brings in a separate development the article does not connect to its subject ("' . mb_substr($unrelated, 0, 80)
                . '…"). Keep background only if it explains the event, gives necessary context, clarifies a dispute, is a directly related development or shows consequences; otherwise remove it and end on the latest relevant verified development.';
        }
        if (! self::isOpinion($post) && ($again = LeadCheck::endingRepeatsOpening((string) $post->title, (string) $post->body))) {
            $fails['ending-repeats-opening'] = 'The last paragraph repeats the headline or the opening ("' . mb_substr($again, 0, 80)
                . '…"). End on a verified next step, a future date, an unresolved question, a relevant consequence or an attributed statement instead.';
        }
        if (! self::isOpinion($post) && ! LinkQuality::wikipediaAllowed() && LinkQuality::hasWikipedia((string) $post->body)) {
            $fails['wikipedia-link'] = 'A Wikipedia link is used in a news article. Link the original statement, the official page or the original report instead, or leave the name unlinked.';
        }
        $long = array_filter($sentences, fn ($s) => str_word_count($s) >= 8);
        if (count($long) !== count(array_unique($long))) {
            $fails['repeated-sentence'] = 'A sentence is repeated within the article.';
        }
        if ($long && self::reusesRecentSentence($post, $long)) {
            $fails['reused-sentence'] = 'Reuses a sentence from a recent article.';
        }
        if (! self::isOpinion($post)) {
            // Money totals must add up wherever the reader sees them; FAQs must not carry figures the article lacks.
            $takeaways = implode("\n", array_map(fn ($t) => is_array($t) ? implode(' ', $t) : (string) $t, (array) $post->takeaways));
            if ($bad = ReportingCheck::arithmeticProblem($post->excerpt . "\n\n" . $post->body . "\n\n" . $takeaways)) {
                $fails['figure-arithmetic'] = 'The parts of a money total do not add up ("' . mb_substr($bad, 0, 90) . '…"). State each total exactly as a named source gives it.';
            }
            foreach (EditorialStandards::faqProblems(array_values((array) $post->faqs), (string) $post->body) as $i => $msg) {
                $fails['faq-' . ($i + 1)] = $msg . ' Correct or remove that FAQ.';
            }
        }
        preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', (string) $post->body, $h);
        foreach ($h[1] ?? [] as $heading) {
            if (in_array(self::norm(strip_tags($heading)), self::GENERIC_HEADINGS, true)) {
                $fails['generic-heading'] = 'Uses a stock template heading ("' . trim(strip_tags($heading)) . '").';
                break;
            }
        }
        // Stock phrases are judged on OUR prose only: text inside quotation marks is
        // something a person said (reporting), not filler the writer added.
        $unquotedHtml = preg_replace('/[“"][^”"]*[”"]/u', ' ', html_entity_decode((string) $post->body, ENT_QUOTES | ENT_HTML5));
        $flat = ' ' . implode(' ', self::sentences($unquotedHtml)) . ' ';
        foreach (self::STOCK_PHRASES as $phrase) {
            if (str_contains($flat, ' ' . self::norm($phrase) . ' ')) {
                $fails['stock-phrase'] = 'Uses the stock phrase "' . $phrase . '".';
                break;
            }
        }
        if (self::takeReusesPhrase($post)) {
            $fails['take-overlap'] = '"Our Take" repeats an 8-word phrase from a recent article\'s "Our Take".';
        }

        // Editorial standards (EditorialStandards; 7 Dec, #95 Hochul): people introduced with full name and title,
        // no loaded political characterization in our own voice, no paragraph that repeats another, and a proposal
        // headlined as a proposal.
        if (! self::isOpinion($post)) {
            $research = is_array($post->research_package) ? $post->research_package : null;
            foreach (EditorialStandards::personIntroProblems((string) $post->body, $research) as $i => $msg) {
                $fails['person-intro' . ($i ? '-' . $i : '')] = $msg;
            }
            if ($phrase = EditorialStandards::loadedLanguage($post->title . "\n" . $post->excerpt . "\n" . $post->body)) {
                $fails['loaded-language'] = 'Uses the politically loaded phrase "' . $phrase . '" in our own voice. Use such words only inside quotation '
                    . 'marks as a named speaker\'s exact words; otherwise describe the position neutrally (for example "warned that she would raise taxes").';
            }
            if ($pair = EditorialStandards::repeatedParagraph((string) $post->body)) {
                $fails['repeated-paragraph'] = 'A paragraph repeats what another paragraph says ("' . mb_substr($pair[1], 0, 80)
                    . '…"). Remove the repetition and use the space for a verified fact the article does not have yet.';
            }
            if ($why = EditorialStandards::headlineProposalProblem((string) $post->title, $research)) {
                $fails['headline-proposal'] = $why;
            }
        }

        // News is not opinion (policy §7): no opinion section inside a news article.
        if (! self::isOpinion($post) && ($label = self::opinionSection((string) $post->body))) {
            $fails['opinion-in-news'] = 'News article contains an opinion section ("' . $label . '").';
        }

        // No rhetorical questions (policy §4): questions outside quotations.
        $plain = html_entity_decode(strip_tags(preg_replace('/<h2[^>]*>.*?<\/h2>/is', ' ', (string) $post->body)));
        $unquoted = preg_replace('/[“"][^”"]*[”"]/u', ' ', $plain);
        if (substr_count($unquoted, '?') >= 2) {
            $fails['rhetorical-question'] = 'Uses rhetorical questions outside quotations.';
        }

        // A weekday that does not match its date is a factual error a calendar settles (policy section 2).
        if ($bad = \App\Support\DraftCheck::wrongWeekdays((string) $post->body . ' ' . $post->excerpt, $post->published_at)) {
            $fails['wrong-weekday'] = 'Weekday does not match the date: ' . implode('; ', array_slice($bad, 0, 3))
                . '. Check the date in the sources and use the weekday from the DATE CONTEXT calendar, or write the date without a weekday.';
        }

        return $fails;
    }

    /**
     * Formulaic phrases the writer had converged on (and the AI's usual fillers).
     * The writer prompts are told to avoid exactly this list; this enforces it.
     */
    public const STOCK_PHRASES = [
        'the lesson is', 'the lesson here', 'is a reminder', 'a reminder that', 'serves as a reminder',
        'the takeaway', 'the bottom line', 'why this matters', 'why it matters', 'what stands out',
        'make no mistake', 'remains to be seen', 'only time will tell', 'at the end of the day',
        'not theater', 'instead of theater', 'the real issue is', 'for readers', 'americans should',
        'readers should', 'it is worth noting', "it's worth noting", 'one thing is clear',
        'now more than ever', 'speaks volumes', 'should pay attention', 'worth defending',
        'in todays fast paced world', 'distant promises',
        // Editorial policy §5 — generic AI filler
        'in a shocking turn of events', 'sparked widespread debate', 'raises serious questions',
        'as the situation continues to unfold', 'stark reminder', 'sent shockwaves',
        'in an increasingly divided nation', 'underscores the importance of',
        'reignited a national conversation', 'highlights growing concerns', 'the coming days will be critical',
        // Vague attribution (policy §3) — name the outlet or official instead
        'the sources said', 'the sources also said', 'the sources describe', 'sources say', 'sources said',
        'reports indicate', 'reports said', 'reports identified', 'according to reports',
        // Robotic source-talk: name the actual outlet, official or document, or just state the sourced fact
        'the supplied reporting', 'the available reporting', 'the outlet also noted', 'according to the outlet',
        'the outlet reported', 'the outlet said',
    ];

    /** Is this an Opinion-section piece (single-author argument, not news)? */
    /**
     * Editorial scorecard (no model calls): ten dimensions from the fact-check, the source rules and the
     * publish rules. CRITICAL dimensions (facts, sources, freshness, headline, history) block publication
     * whatever the overall score: a high score never overrides a critical factual error. Stored with the
     * fact-check (fact_check.scorecard) and shown in the admin.
     *
     * @return array{score:int, blocked:bool, critical_failed:array<int,string>, failed:array<int,string>, checks:array<string,array{pass:?bool, critical:bool, note:string}>}
     */
    public static function scorecard(Post $post): array
    {
        $fc = (array) $post->fact_check;
        $issues = collect($fc['issues'] ?? []);
        $critical = $issues->where('severity', 'critical');
        $fails = self::failures($post);
        $wording = self::originality($post);
        $words = str_word_count(strip_tags((string) $post->body));
        $decision = (string) ($post->research_package['verification']['decision'] ?? '');
        $headline = $critical->filter(fn ($i) => preg_match('/^The (headline|excerpt) (says|states)/', (string) ($i['problem'] ?? '')));
        $figures = $critical->filter(fn ($i) => str_starts_with((string) ($i['problem'] ?? ''), 'The article presents money figures'));
        $has = fn (array $prefixes) => (bool) array_filter(array_keys($wording), fn ($k) => (bool) array_filter($prefixes, fn ($p) => str_starts_with($k, $p)));
        $research = is_array($post->research_package) ? $post->research_package : null;
        $place = self::isOpinion($post) ? null : EditorialStandards::headlineMissingPlace((string) $post->title, $research);
        $history = $critical->filter(fn ($i) => preg_match('/\b(1[89]|20)\d\d\b/', (string) ($i['claim'] ?? '') . ' ' . ($i['problem'] ?? '')));
        $c = fn (?bool $pass, bool $crit, string $note) => ['pass' => $pass, 'critical' => $crit, 'note' => $note];

        $checks = [
            'factual_accuracy' => $c(($fc['verdict'] ?? null) === 'ready' && $critical->isEmpty(), true,
                'Fact-check ' . ($fc['verdict'] ?? 'not run') . ', ' . $critical->count() . ' critical, ' . (int) ($fc['claims_checked'] ?? 0) . ' claims checked.'),
            'source_reliability' => $c($decision === 'verified' || str_starts_with($decision, 'approved_') || self::distinctSourceCount($post) >= 2, true,
                ($decision ?: 'no source decision') . ', ' . self::distinctSourceCount($post) . ' distinct source(s).'),
            'news_freshness' => $c(self::staleness($post) === null, true, self::staleness($post) ?? 'Event and source are current.'),
            'headline_accuracy' => $c($headline->isEmpty() && ! $has(['headline-proposal']), true, $headline->isNotEmpty() ? (string) $headline->first()['problem']
                : ($wording['headline-proposal'] ?? 'Headline claims match the sources.')),
            'figure_consistency' => $c($figures->isEmpty() && ! ($figFail = collect($fails)->first(fn ($v, $k) => $k === 'figure-arithmetic' || str_starts_with($k, 'faq-'))), true,
                $figures->isNotEmpty() ? (string) $figures->first()['problem'] : ($figFail ?? 'No unexplained difference between money figures; totals add up.')),
            'people_identified' => $c(! $has(['person-intro']), false, $has(['person-intro']) ? (string) collect($wording)->first(fn ($v, $k) => str_starts_with($k, 'person-intro')) : 'People introduced with full name and title.'),
            'political_neutrality' => $c(! $has(['loaded-language']), false, $wording['loaded-language'] ?? 'No loaded political language in our own voice.'),
            'headline_context' => $c($place === null, false, $place === null ? 'Headline names the place, or none is needed.' : "Headline does not name the place ({$place})."),
            'historical_accuracy' => $c($history->isEmpty(), true, $history->isEmpty() ? 'No dated claim was found wrong.' : (string) $history->first()['problem']),
            'originality' => $c(! $has(['headline-echo', 'near-duplicate-sentence', 'repeated-paragraph', 'repeated-sentence']) && ! isset($fails['ai-tell']), false,
                isset($fails['ai-tell']) ? $fails['ai-tell'] : 'Own wording, no copied structure flagged.'),
            'writing_quality' => $c(! array_intersect(array_keys($wording), ['lead-missing', 'excerpt-repeats-lead', 'background-ending', 'unrelated-ending', 'ending-repeats-opening']), false,
                $wording ? implode(' ', array_slice($wording, 0, 1)) : 'Lead, structure and ending pass.'),
            'seo_quality' => $c($post->seo_score === null ? null : PublicationSeo::passes($post->seo_score), false, 'SEO score ' . ($post->seo_score ?? 'not analyzed') . '.'),
            'adsense_quality' => $c(! array_intersect(array_keys($fails), ['thin', 'outreach', 'ai-tell', 'disabled-section', 'public-source-section']), false,
                "{$words} words" . (array_intersect(array_keys($fails), ['thin', 'outreach']) ? '; ' . ($fails['thin'] ?? $fails['outreach']) : '; no thin-content or fabricated-outreach signal.')),
            'reader_value' => $c($words >= 500 && (filled($post->takeaways) || filled($post->faqs) || substr_count((string) $post->body, '<h2') >= 2), false,
                $words >= 500 ? 'Substantial, with ' . (filled($post->faqs) ? 'FAQs' : (filled($post->takeaways) ? 'takeaways' : 'sections')) . '.' : 'Short article.'),
        ];

        $rated = array_filter($checks, fn ($x) => $x['pass'] !== null);
        $failed = array_keys(array_filter($checks, fn ($x) => $x['pass'] === false));
        $criticalFailed = array_keys(array_filter($checks, fn ($x) => $x['pass'] === false && $x['critical']));

        return [
            'score' => $rated ? (int) round(100 * count(array_filter($rated, fn ($x) => $x['pass'])) / count($rated)) : 0,
            'blocked' => (bool) $criticalFailed,
            'critical_failed' => $criticalFailed,
            'failed' => $failed,
            'checks' => $checks,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * Does the text claim outreach WE did ("did not respond to requests for comment")? A sentence that credits
     * another outlet with it ("The New York Post noted that Texas A&M did not respond to requests for comment",
     * "…told Fox News") reports that outlet's outreach and is fine (7 Dec: #92 was blocked for exactly that).
     * "We reached out" / "told The True Defender" are always ours.
     */
    public static function impliesOutreach(string $plainLower): bool
    {
        foreach (preg_split('/(?<=[.!?])\s+/u', $plainLower) ?: [] as $sentence) {
            foreach (self::OUTREACH as $n) {
                if (! str_contains($sentence, $n)) {
                    continue;
                }
                $ours = str_contains($n, 'true defender') || str_starts_with($n, 'we ');
                $credited = preg_match('/\b(reported|noted|wrote|said|says|according to|told|in a statement to)\b/u', $sentence)
                    && ! preg_match('/\b(we|us|our|this newsroom|the true defender|thetruedefender)\b/u', $sentence);
                if ($ours || ! $credited) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isOpinion(Post $post): bool
    {
        static $opinionId = null;
        $opinionId ??= (int) \App\Models\Category::where('slug', 'opinion')->value('id');

        return $opinionId && (int) $post->category_id === $opinionId;
    }

    /** Does this article's "Our Take" share an 8-word run with a recent "Our Take"? */
    private static function takeReusesPhrase(Post $post): bool
    {
        $mine = self::shingles(\App\Services\Rewriter::takeText((string) $post->body), 8);
        if (! $mine) {
            return false;
        }
        foreach (Post::where('status', 'published')->where('id', '!=', $post->id ?? 0)
            ->latest('published_at')->take(30)->pluck('body') as $body) {
            if (array_intersect_key($mine, self::shingles(\App\Services\Rewriter::takeText((string) $body), 8))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,true> every run of $n consecutive normalized words */
    private static function shingles(string $text, int $n): array
    {
        $w = array_values(array_filter(explode(' ', self::norm($text))));
        $out = [];
        for ($i = 0; $i + $n <= count($w); $i++) {
            $out[implode(' ', array_slice($w, $i, $n))] = true;
        }

        return $out;
    }

    /** Stock section labels that make every article look the same. */
    private const GENERIC_HEADINGS = [
        'background context', 'background and context', 'background', 'context', 'what happens next',
        'whats next', 'what comes next', 'why it matters', 'why this matters', 'key details', 'the details',
        'the bottom line', 'bottom line', 'looking ahead', 'conclusion', 'final thoughts', 'the big picture',
    ];

    /** Lowercased words only — for comparing text regardless of punctuation. */
    private static function norm(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', '', mb_strtolower(html_entity_decode($text)))));
    }

    /**
     * Normalized sentences of an HTML body, excluding headings and the automatic
     * "Related: <title>" link line (SeoOptimizer adds it; two articles linking the
     * same story would otherwise count as a reused sentence).
     */
    private static function sentences(string $html): array
    {
        $html = preg_replace('/<p[^>]*class="[^"]*related-inline[^"]*"[^>]*>.*?<\/p>/is', ' ', $html);
        $plain = strip_tags(preg_replace('/<h2[^>]*>.*?<\/h2>/is', ' ', str_replace('</p>', ' </p>', $html)));
        $parts = preg_split('/(?<=[.!?])\s+/', html_entity_decode($plain)) ?: [];

        return array_values(array_filter(array_map([self::class, 'norm'], $parts)));
    }

    /** Does the opening sentence start by repeating the headline (first 5+ words)? */
    private static function echoesHeadline(string $title, string $first): bool
    {
        $t = explode(' ', self::norm($title));
        $n = min(5, count($t));
        if ($n < 3) {
            return false;
        }

        return implode(' ', array_slice(explode(' ', $first), 0, $n)) === implode(' ', array_slice($t, 0, $n));
    }

    /** Is any long sentence identical to one in our 30 most recent published articles? */
    private static function reusesRecentSentence(Post $post, array $long): bool
    {
        $mine = array_flip($long);
        foreach (Post::where('status', 'published')->where('id', '!=', $post->id ?? 0)
            ->latest('published_at')->take(30)->pluck('body') as $body) {
            foreach (self::sentences((string) $body) as $s) {
                if (isset($mine[$s])) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function passes(Post $post): bool
    {
        return self::failures($post) === [];
    }

    /** Count distinct sources, by host where URLs are present. */
    public static function distinctSourceCount(Post $post): int
    {
        // Independent pieces of reporting, not websites: copies, syndication and aggregators share a group
        // (see SourceRelations). Older records without relationship data fall back to counting hosts.
        if (is_array($post->sources)) {
            $groups = [];
            foreach ($post->sources as $s) {
                if (is_array($s) && isset($s['group']) && ($s['kind'] ?? 'news') !== 'background_only') {
                    $groups[(int) $s['group']] = true;
                }
            }
            if ($groups) {
                return count($groups);
            }
        }
        $hosts = [];
        $names = [];

        if (is_array($post->sources)) {
            foreach ($post->sources as $s) {
                $url = is_array($s) ? ($s['url'] ?? null) : null;
                $name = is_array($s) ? ($s['name'] ?? null) : (is_string($s) ? $s : null);
                if ($url && ($h = parse_url($url, PHP_URL_HOST))) {
                    $hosts[strtolower(preg_replace('/^www\./', '', $h))] = true;
                } elseif ($name) {
                    $names[mb_strtolower(trim($name))] = true;
                }
            }
        }

        if (! $hosts && ! $names && filled($post->source_url)) {
            if ($h = parse_url($post->source_url, PHP_URL_HOST)) {
                $hosts[strtolower(preg_replace('/^www\./', '', $h))] = true;
            } elseif (filled($post->source_name)) {
                $names[mb_strtolower(trim($post->source_name))] = true;
            }
        }

        return count($hosts) + count($names);
    }
}
