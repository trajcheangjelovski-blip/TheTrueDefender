<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * INDEPENDENT FACT-CHECK (pipeline stage 5). A separate model call — not the
 * writer reviewing itself — compares every factual claim in an article against
 * the collected source texts only (never the model's own knowledge).
 *
 * The verdict is decided in CODE from the issues found, not by trusting the
 * model's own verdict: any critical problem blocks publication, and an article
 * with no source evidence can never be "ready".
 *
 * Verdicts: ready | needs_rewrite (fixable errors) | needs_research (claims the
 * sources don't establish) | rejected (insufficient evidence for the story).
 */
class FactChecker
{
    public const VERDICTS = ['ready', 'needs_rewrite', 'needs_research', 'rejected'];

    /** Most findings one fact-check may list (keeps the JSON answer finite). */
    public const MAX_ISSUES = 20;

    /** Findings allowed in the shorter retry after an answer was cut off. */
    public const RETRY_ISSUES = 8;

    /**
     * @param array<int,array{name?:string,url?:string,title?:?string,published_at?:?string,text:string}> $sources
     * @param string|null $asOf original publication date (for revisions of older articles)
     */
    public function check(AiClient $ai, string $title, string $bodyHtml, array $sources, ?string $asOf = null, bool $opinion = false, ?array $research = null, string $excerpt = '', string $social = ''): array
    {
        // Independent check on its OWN model (default gpt-5.4) — never the writer's.
        // An unavailable model holds the article; it is never "passed" by fallback.
        $model = \App\Support\AiModels::factCheck();
        if (! \App\Support\AiModels::available($model)) {
            return ['error' => "fact-check model {$model} is not available to this API key"]
                + $this->result('needs_research', [], 0, [], [], [], false, "Held for review: the fact-check model {$model} is not available.");
        }

        $sources = array_values(array_filter($sources, fn ($s) => str_word_count((string) ($s['text'] ?? '')) >= 60));
        if (! $sources) {
            return $this->result('needs_research', [], 0, [], [], [], false, 'No source evidence was available to verify this article.');
        }

        $evidence = '';
        foreach (array_slice($sources, 0, 8) as $i => $s) {
            $evidence .= "\n\nSOURCE " . ($i + 1) . ' — ' . ($s['name'] ?? 'source')
                . (filled($s['published_at'] ?? null) ? ', published ' . $s['published_at'] : '')
                . (! empty($s['later']) ? ' [PUBLISHED OR UPDATED AFTER OUR ARTICLE — facts found only here are later developments]' : '')
                . (filled($s['url'] ?? null) ? ' — ' . $s['url'] : '')
                . SourcePacket::relationLine($s) . "\n"
                // Same excerpt lengths the writer saw (Rewriter::writeArticle), so the
                // checker never judges against less evidence than the writer had.
                . Str::limit(trim(strip_tags((string) $s['text'])), $i === 0 ? 5500 : 3500, ' […]');
        }

        $article = trim(preg_replace("/\n{3,}/", "\n\n", strip_tags(str_replace(['</p>', '</h2>'], ["</p>\n\n", "</h2>\n"], $bodyHtml))));
        $kind = $opinion ? 'an OPINION column (judge only its factual claims, not its arguments)' : 'a NEWS article';
        $asOfLine = $asOf
            ? "This is a revision of an article originally published at {$asOf}. The events it describes may have happened "
              . "BEFORE that moment — that is normal and is NOT an error; never flag an event date for being earlier than the "
              . "publication date. Judge facts as the sources report them. A fact counts as a LATER development only if it "
              . "appears solely in sources marked as published or updated after our article — if any other source also "
              . "has it, it was known in time and is fine in the body. A later development may appear only inside a "
              . "paragraph beginning \"Update (\"; if one appears anywhere else, flag it as MINOR (an editor reviews every "
              . "revision) with the fix \"Move into the dated Update note\".\n"
            : '';

        // Event identity + freshness from the research stage (ResearchAnalyst).
        $identityLine = $research
            ? "A RESEARCH PACKAGE identifies the ONE event this article must cover (its date, place, people and latest "
              . "development). Flag as CRITICAL: any victim, suspect, date, place or circumstance that belongs to a "
              . "DIFFERENT incident (fix: \"Remove the details of the other incident: …\"); and a headline or lead that "
              . "presents an older event or development as new when the package's latest development is something else "
              . "(fix: lead with the latest development). The package only identifies the event — verify every fact "
              . "against the SOURCE EXCERPTS.\n"
            : '';
        // One source (SourcePolicy): allowed, but every claim must be attributed to it.
        $identityLine .= \App\Support\SourcePolicy::checkerNote($research);

        $system = <<<SYS
        You are an independent fact-checker for an American news publication. You did NOT write the
        text below. Check {$kind} against the SOURCE EXCERPTS ONLY — never use your own knowledge to
        accept or reject a claim. {$asOfLine}{$identityLine}
        Check every factual claim, especially: names, ages, dates and days of the week, locations, victim
        and injury counts, weapons, arrest and charge details, court rulings, political statements, laws,
        dollar figures, statistics, chronology, attribution, and exact quotations (must be verbatim).
        Also flag: internal contradictions; details no source supports (invented scenes, emotions,
        dialogue, eyewitnesses, interviews); claims of our own reporting or outreach; and, in news,
        editorial opinion presented as reporting.
        Severity:
        - critical: a wrong or unsupported name, number, age, date, weapon, count, charge, ruling or quote;
          a fabricated detail; an internal contradiction about a key fact; misattribution.
        - minor: wording that overstates or understates a supported fact, missing attribution, small
          imprecision.
        - Also minor: vague attribution such as "the sources said", "reports said" or "reports identified" —
          the fix names the specific outlet or official.
        List ONLY problems. Never list a claim the sources support — supported claims are simply not issues.
        Different wordings of the SAME fact are consistent, not errors: "four people were killed" and "three
        children and a teacher were killed" describe the same victims; "about 570 acres" and "570 acres" agree.
        Do not flag word choice or paraphrase as critical when the fact itself matches the sources.
        Before flagging missing attribution, reread the exact sentence and its connected passage.
        If the article already names the relevant official, document or outlet there, do NOT claim it
        is missing or demand that the name be repeated in every sentence. Quote the actual offending
        words in claim, not a paraphrase that omits attribution already present in the article.
        An outlet named at the start of one connected passage can support the sentences that follow;
        request a new attribution only when the source changes or the reader could mistake who made a claim.
        Accurate paraphrases need not use the source's identical wording; exact wording is required
        only inside quotation marks. Do not manufacture an issue to fill the issues array.
        Your own memory is not evidence: never flag as wrong an age, date, title, figure or spelling that a
        source states the same way. If you believe a source itself is wrong, put it in source_conflicts, never
        in issues or unverified. A typo or inconsistency inside the research package is not an error in the
        article when the article matches the sources. Wording copied accurately from a source, or wording that
        is merely ambiguous, is minor at most, never critical. If your explanation concludes that the article
        is right, do not list the claim at all.
        Distinguish dated updates and geographic scope from contradictions. A later acreage count
        can supersede an earlier one, and a specific locality can lie within a broader named region.
        Check what the sources actually establish; flag misleading chronology or scope when present,
        but do not declare those descriptions conflicting merely because their wording differs.
        Track each named person together with the exact role, party, office, district and opponent shown
        in the source. Similar names are not interchangeable. Never infer one candidate's race from
        nearby facts about another candidate. Never expand a surname to a first and last name unless
        that full name appears in the supplied excerpts. If the research only identifies someone by
        surname, keep that name form or omit it. Read the full connected passage before identifying a
        race: when the article clearly states which contest is for Senate and later describes a separate
        House seat opened by that Senate bid, do not invent a contradiction or claim the article has
        assigned the wrong race. Flag a candidate/race error as critical only when the text directly
        assigns a person to a different race or the evidence clearly establishes the mismatch. If wording
        is genuinely ambiguous to readers, describe that ambiguity as minor and suggest a narrow
        clarification. Do not treat omitted biographical detail as an error unless it changes a material
        fact. A concise omission is better than a guessed identity.
        When a source says officials have not publicly established a connection, the article may report
        exactly that. Do not call the qualification unverified or infer that the investigations are
        connected. Do not flag a correct, verbatim excerpt from the source as an altered quotation.
        Minor findings must describe an actual factual imprecision or real attribution ambiguity, not
        a preference for closer paraphrase when the article preserves the same fact and qualification.
        If sources genuinely conflict on a fact, list it under source_conflicts. That is NOT an error when the
        article attributes each version or notes the conflict; if the article states one version as settled
        fact, flag it as minor with the fix "attribute each version".
        For every issue give a concrete fix based on the sources, or "" if the sources can't settle it.
        ORIGINAL REPORTING AND INDEPENDENCE: a source marked DERIVED or AGGREGATOR repeats another outlet's
        reporting. It does not independently confirm that outlet's facts; flag as minor an article that treats
        repeated coverage of one interview as several confirmations, and as critical an interview, quotation or
        statement credited to the wrong outlet or person.
        QUOTATIONS: every direct quotation must be one continuous verbatim passage by the person it is attributed
        to. Flag as critical a quotation that joins separate remarks (even from the same interview), changes words,
        drops words that change the meaning, or credits remarks to a different occasion than the source does.
        STATEMENT CHRONOLOGY: keep each statement with the occasion and date the source gives (an earlier interview
        versus a later press appearance). Flag as critical an article that presents an earlier remark as made at a
        later event, or a source's publication date as the date of the event or statement.
        NUMBERS AND UNITS: compare every quantity with its unit and the transaction or period it describes.
        Gallons, barrels, liters and metric tons are different measures and must never be converted by the writer.
        Flag as critical any figure the sources do not state, a changed unit, or two different figures presented as the
        same quantity; ignore rounding differences under about 1%.
        OPENING AND ENDING: flag as minor an excerpt that repeats the lead's sentences, a lead that restates the
        headline instead of the central verified development, and an ending on incidental background (for example
        how long a venue has operated) when a verified follow-up or latest development is available.
        DEVELOPING EVENTS: judge chronology as the evidence gives it. Reporting evolves: a later report can
        supplement, correct or supersede an earlier one. Different figures are NOT a contradiction until you compare
        geographic scope, time period, what is counted (people, households, customers, buildings, facilities and sites
        are different units) and the issuer. An earlier count and a later count can both be right; flag as critical only
        a superseded or unverified figure stated as current, a changed unit or category, or two figures presented as the
        same thing when they are not. Genuine conflicts (the same scope and time, different values) must be attributed.
        WAVES AND STAGES: statements about different stages of an attack (no warning before the first wave, a warning
        before a later wave that arrived too late for sirens) are compatible unless they describe the SAME stage
        differently. Never call compatible accounts contradictory; flag an article that merges stages or presents one
        stage's warning as another's.
        OFFICIAL CLAIMS: a government, military, company or official statement establishes only that it was said.
        Flag as critical a claim by Russia, Ukraine, the U.S. or any party stated as established fact without
        attribution or independent corroboration, and an explanation offered by an official (for example a software
        problem) presented as the verified cause.
        RELEVANCE: flag as minor a paragraph, above all the last one, about a separate development that the article does
        not connect to its subject (it must explain the event, give necessary context, clarify a dispute, be directly
        related, or show consequences). Flag a Wikipedia link used in a news article.
        POLLS: every percentage belongs to ONE poll, population and measure. Flag as critical a decided-voter
        percentage written as a share of all residents or respondents, a likely-voter or registered-voter figure presented
        as the whole population, an expectation ("the movement will continue") presented as support, and a poll
        described without its organization or with the wrong question. Check fieldwork and release dates, sample size
        and whether undecided respondents are included against the packets.
        LEGAL STATUS: separate what voters decide now, what the government says it will do afterward and what the law
        actually permits. Flag as critical any implication that a non-binding vote changes constitutional status by
        itself, a court finding stated as settled when proceedings are ongoing or appealed, and a predicted legal
        outcome. Contested interpretations (for example First Nations consultation) are attributed.
        PETITIONS: signatures submitted are not signatures verified by the election authority; separate petitions are
        separate campaigns. Flag a submitted count called verified, or two campaigns merged.
        SPEECH DATES AND FALSE CONFLICTS: before accepting a claim that sources conflict, check whether they describe
        different events, dates, places, populations, legal questions or stages. Flag as minor an article that tells
        readers that reports differ about a date an official record or transcript in the packets settles, and as
        critical a quotation moved to the wrong appearance.
        WEEKDAYS: a weekday belongs to the event the source attaches it to. "Told The Post on Sunday" dates the
        interview, not the report's publication. Flag as critical a weekday moved to a different event (for example a
        report said to be "published Sunday" when the source dates an interview to Sunday) and any weekday no source gives.
        LAWS AND LEGAL CONCLUSIONS (any story): every condition a source gives for a law (knowingly, intentionally,
        willfully, if convicted, above a threshold) is part of the fact. Flag as critical a sentence, headline or excerpt
        that states what a law requires or punishes without that condition; and any sentence that says in our own voice
        that a person or institution broke, violated, contradicted, defied or acted "despite" a law when no court,
        regulator, prosecutor or official finding in the sources says so. An allegation, a criminal charge, an internal
        finding and a conviction are different statuses: flag one presented as another.
        OLD EVENTS NEWLY REPORTED: when the underlying incident happened months or years before the report, flag as
        critical an opening (headline, first two paragraphs) that does not say when it happened or presents it as new.
        NON-RESPONSES: flag as critical a sentence saying someone did not respond, declined to explain or did not
        clarify something unless a source says that party did not answer about that same thing.
        MONEY FIGURES: check what each amount is (existing spending, new revenue, one-time or initial money, a total;
        per year or in all; which year). Flag as critical two totals presented as "different" or conflicting without an
        explanation of what each includes, amounts added together that have different purposes or periods, and a total
        that contradicts the official source's figure when a packet gives it.
        PEOPLE: flag as minor a person introduced without full name or without the title the sources give, and as
        critical a person given a title or position the sources do not state.
        POLITICAL LANGUAGE: flag as critical a loaded political characterization ("liberal wish list", "radical left",
        "job-killing") written in our own voice or as an unquoted paraphrase; it may appear only as a named speaker's
        exact words in quotation marks.
        EVENT LIFECYCLE: flag as critical a completed event described as ongoing, a result stated that no packet
        reports, and a preview whose scheduled event has passed; flag an ending that repeats the headline or opening.
        TERMS, ACTIONS AND CONTEXT: flag as critical, with the fix from the sources: a legal, financial, political,
        military or medical term other than the one the sources use for that fact (court costs called a fine, charged
        called convicted or sentenced, arrested called convicted, suspended called fired, proposed called approved or
        enacted, approved called implemented, alleged called confirmed, temporary called permanent, postponed called
        canceled, a religious authority called a government authority); a planned or attempted action written as
        completed (a pilot arrested before boarding written as having flown); an action credited to the wrong actor
        (the airline suspended the pilot, written as the airline suspending his license); another outlet's
        speculation or analysis stated as fact; and a left-out fact that changes what happened (a temporary request
        reported as a ban, an allegation reported as proven).
        HEADLINE AND SUMMARY: flag as critical a headline or summary that states or implies something the body and
        sources do not establish (an action that did not happen, guilt, a motive, a consequence), and a summary that
        is not a complete sentence. Flag as critical a headline or summary that swaps the body's specific legal,
        regulatory or technical term for a broader or different one, or widens who it applies to (8 Dec: a rule
        on "performance improvement periods" for underperforming workers headlined as limiting "performance
        reviews").
        Set sensitive=true when the story involves deaths, injuries, minors, sexual crimes, or criminal
        allegations against named people.
        SYS;

        // Writer v2 (10 Dec 2026): the headline, summary and social post are judged one at a time, as a reader meets them.
        if (\App\Support\WriterV2::enabled()) {
            $system .= "\n" . \App\Support\WriterV2::READER_TEST;
        }

        $user = \App\Support\DateContext::block() . "\n\nDATE CHECKS: verify every weekday written next to a date against the "
            . 'CALENDAR above (or, for older dates, the source) and flag a mismatch as critical (fix: the correct weekday, or remove it). '
            . 'Flag as critical "today", "yesterday", "this week" or similar that is not true relative to TODAY, and a headline or lead '
            . 'that presents as new a development whose newest source is more than 7 days before TODAY. Flag as critical a date '
            . 'that belongs to a different event in the sources (e.g. the death date given as the attack date), a source weekday '
            . 'resolved to the wrong calendar date (count it from that source\'s publication date), a wrong year, and any specific '
            . 'date no source states. These checks use the calendar, not your own knowledge; every other fact is still judged '
            . 'against the SOURCE EXCERPTS only.'
            . "\n\nHEADLINE: {$title}\n\n" . (trim($excerpt) !== '' ? 'SUMMARY: ' . trim(strip_tags($excerpt)) . "\n\n" : '')
            . (trim($social) !== '' ? 'SOCIAL POST: ' . trim(strip_tags($social)) . "\n\n" : '')
            . "ARTICLE:\n" . Str::limit($article, 9000, '')
            . ($research ? "\n\n=== RESEARCH PACKAGE (event identity) ===\n" . \App\Services\ResearchAnalyst::identityBlock($research) . \App\Services\ResearchAnalyst::developingBlock($research) : '')
            . "\n\n=== SOURCE EXCERPTS ==={$evidence}"
            . "\n\n" . \App\Support\NewsCalendar::block()
            . "\n\nJUDGE ONLY AGAINST THE SOURCES: flag a claim only when the source excerpts or research package "
            . 'contradict it or do not state it. Never flag a claim because of what you remember about who holds an '
            . 'office, election results, or whether an event has happened.'
            . "\n\nOUTPUT LIMITS: list each problem ONCE (at most " . self::MAX_ISSUES . "), most serious first. Put only real "
            . 'problems in issues — never a claim you found supported. Keep each problem and fix to one or two sentences.';

        // maxItems caps every list: a local model once repeated the same 14 findings until it hit its
        // output limit, so the JSON never closed and the whole fact-check was lost.
        $schema = fn (int $maxIssues) => [
            'claims_checked' => ['type' => 'integer'],
            'issues' => ['type' => 'array', 'maxItems' => $maxIssues, 'items' => [
                'type' => 'object',
                'properties' => [
                    'claim' => ['type' => 'string'],
                    'problem' => ['type' => 'string'],
                    'severity' => ['type' => 'string', 'enum' => ['critical', 'minor']],
                    'fix' => ['type' => 'string'],
                ],
                'required' => ['claim', 'problem', 'severity', 'fix'],
                'additionalProperties' => false,
            ]],
            'source_conflicts' => ['type' => 'array', 'maxItems' => 8, 'items' => ['type' => 'string']],
            'unverified' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string']],
            // 7 Dec: no "source_support" list any more (which claims each source backs). Nothing read it, and it
            // cost every fact-check call 100-450 output tokens on the local GPU (~42 ms each).
            'sensitive' => ['type' => 'boolean'],
            'summary' => ['type' => 'string'],
        ];
        $data = $ai->json('fact_check', $system, $user, $schema(self::MAX_ISSUES), $model, 240, \App\Support\AiModels::factCheckEffort());

        // 16 Dec 2026: two long court/crime stories in a row ran past the local model's 8,192-token output limit,
        // so the JSON never closed and both stories were held unchecked. One shorter retry instead.
        if (! $data && str_contains((string) $ai->lastError(), 'cut off (length)')) {
            Log::warning('Fact-check output was cut off; retrying once with a shorter answer.');
            $data = $ai->json('fact_check', $system, $user . "\n\nYOUR PREVIOUS ANSWER WAS TOO LONG AND WAS CUT OFF. Think briefly. "
                . 'List at most ' . self::RETRY_ISSUES . ' problems, the most serious first, each problem and fix in ONE short sentence; '
                . 'keep unverified, source_conflicts and the summary short.', $schema(self::RETRY_ISSUES), $model, 240, 'low');
        }

        if (! $data) {
            // Never assume a pass: the article stays held and the reason is recorded.
            return ['error' => (string) ($ai->lastError() ?? 'AI call failed')]
                + $this->result('needs_research', [], 0, [], [], [], false, 'The fact-check could not be completed (AI call failed).');
        }

        $issues = array_values(array_filter((array) ($data['issues'] ?? []), fn ($i) => is_array($i) && filled($i['claim'] ?? null)));
        // The same finding listed twice counts once (models repeat themselves).
        $issues = array_values(collect($issues)->unique(fn ($i) => mb_strtolower(trim((string) $i['claim'])) . '|' . mb_strtolower(trim((string) ($i['problem'] ?? ''))))->all());
        // A "minor finding" that concludes the claim is fine is not a finding: the local model
        // lists checked claims anyway ("... This is supported. No error."), and each one cost a
        // needless fix pass that rewrote and shortened the article.
        $issues = array_values(array_filter($issues, fn ($i) => ($i['severity'] ?? '') === 'critical' || ! self::saysNoProblem((string) ($i['problem'] ?? ''))));
        // A "critical" finding whose own explanation says the article states what a source states, or is
        // correct, is not a block (8 Dec: "Source 2 states Ocasio-Cortez is 37. The article repeats this",
        // "The article correctly identifies the day as Sunday"). Kept visible as minor. Code checks below are
        // not touched.
        foreach ($issues as $k => $i) {
            if (($i['severity'] ?? '') === 'critical' && self::agreesWithSource((string) ($i['problem'] ?? ''))) {
                $issues[$k]['severity'] = 'minor';
                $issues[$k]['problem'] = trim((string) $i['problem']) . ' (Not a block: the checker\'s own explanation says the article matches a source or is correct.)';
            } elseif (($i['severity'] ?? '') === 'critical' && self::noOpFix($i, $title, $excerpt)) {
                // 16 Dec 2026, #805: "Change headline to: 'Army soldier testifies he did not believe…'", the headline
                // it already had ("didn't"), held a correct story twice. A fix that changes nothing is not a finding.
                $issues[$k]['severity'] = 'minor';
                $issues[$k]['problem'] = trim((string) $i['problem']) . ' (Not a block: the proposed fix leaves the text as it is.)';
            }
        }
        $issues = array_merge($issues, \App\Support\ExactQuoteVerifier::findings($bodyHtml, $sources, $issues));
        $issues = array_merge($issues, \App\Support\NamedEntityVerifier::findings($bodyHtml, $sources, $issues));
        $issues = array_merge($issues, \App\Support\NumberUnitCheck::findings($bodyHtml, $sources));
        $issues = array_merge($issues, \App\Support\FigureCheck::findings($bodyHtml, $research));
        $issues = array_merge($issues, \App\Support\PoliticalCheck::findings($bodyHtml, $research));
        // The headline and excerpt are claims too: absolute terms ("last", "original", "only"…) and figures must
        // match the sources and the body (HeadlineClaimCheck; 7 Dec, "Last Original Navajo Code Talker").
        if (! $opinion) {
            // The social post (writer v2) is held to the same rule as the summary.
            $issues = array_merge($issues, \App\Support\HeadlineClaimCheck::findings($title, $bodyHtml, $sources, trim($excerpt . (trim($social) !== '' ? ' ' . $social : ''))));
            // Weekdays tied to the wrong event, legal conclusions and dropped legal conditions, old events left
            // undated in the opening (ReportingCheck; 7 Dec, #92 Texas A&M: "published Sunday", "contradicts state law").
            $issues = array_merge($issues, \App\Support\ReportingCheck::findings($title, $bodyHtml, $sources, $excerpt, $research));
        }
        // A "finding" with no real explanation (e.g. problem = "critical") is
        // malformed model output: keep it visible to the editor, but as minor —
        // a block must rest on a stated reason.
        foreach ($issues as $k => $i) {
            $why = trim((string) ($i['problem'] ?? ''));
            // Only an empty reason or a bare label is malformed — "source says 43" is a real reason.
            if (mb_strlen($why) < 4 || in_array(mb_strtolower(rtrim($why, '.')), ['critical', 'minor', 'error', 'wrong', 'unsupported', 'incorrect', 'false'], true)) {
                $issues[$k]['severity'] = 'minor';
                $issues[$k]['problem'] = $why === '' ? '(no reason given by the checker)' : $why . ' (no reason given by the checker)';
            }
        }
        // A critical finding with no fix used to hold the story with no correction pass
        // at all (verdict needs_research), so almost no draft ever reached "ready".
        // Removing the claim, or stating it exactly as a named source does, is always a
        // safe fix: give the writer that instruction. The re-check still decides, and a
        // removal is never counted as a reader-facing correction (correctableIssues).
        foreach ($issues as $k => $i) {
            if (($i['severity'] ?? '') === 'critical' && blank(trim((string) ($i['fix'] ?? '')))) {
                $issues[$k]['fix'] = 'Remove this claim, or state it only exactly as a named source states it (with attribution).';
            }
        }
        $critical = array_filter($issues, fn ($i) => ($i['severity'] ?? '') === 'critical');
        $unfixable = array_filter($critical, fn ($i) => blank(trim((string) ($i['fix'] ?? ''))));
        $checked = (int) ($data['claims_checked'] ?? 0);
        $unverified = array_values(array_filter((array) ($data['unverified'] ?? []), fn ($claim) => filled($claim)));

        // Verdict decided in code from the evidence — never a score that can
        // outweigh a critical factual error.
        $verdict = match (true) {
            $checked === 0 => 'needs_research',
            (bool) $unverified => 'needs_research',
            (bool) $unfixable => 'needs_research',
            (bool) $critical => 'needs_rewrite',
            default => 'ready',
        };

        return $this->result($verdict, $issues, $checked, (array) ($data['source_conflicts'] ?? []),
            $unverified, [], (bool) ($data['sensitive'] ?? false), (string) ($data['summary'] ?? ''));
    }

    /** Does a critical finding's own explanation say the article states what a source states, or is correct? */
    public static function agreesWithSource(string $problem): bool
    {
        return (bool) preg_match('/\b(the article (repeats|matches|mirrors|reflects) (this|that|it|the source|the phrasing|this phrasing|the wording)'
            . '|the article and source \d+ (both )?(state|say|give|report|list)'
            . '|the article correctly (states|identifies|reports|says|gives|attributes|places|dates|names|quotes)'
            . '|the article (states|identifies|reports|says|gives|has|cites|attributes) [^.]{0,60}\bcorrectly'
            . '|which matches (the )?source'
            . '|not (an|a factual) error|not critical)/iu', $problem);
    }

    /**
     * Does a finding's fix change nothing? True when the fix says no change is needed, or every text it quotes
     * reads the same (contractions, case and punctuation aside) as the headline, the summary or the text the
     * claim quotes. A fix that quotes nothing, or quotes a different wording, is a real fix.
     */
    public static function noOpFix(array $issue, string $title = '', string $excerpt = ''): bool
    {
        $fix = trim((string) ($issue['fix'] ?? ''));
        if (preg_match('/^(none|n\/a|no (change|fix|correction|issue)s?( (is |are )?(needed|required|necessary))?|leave (it|as is)( as it is)?)\.?$/iu', $fix)) {
            return true;
        }
        $quoted = self::quotedSpans($fix);
        if ($quoted === []) {
            return false;
        }
        $current = array_map([self::class, 'sameText'], array_merge([$title, strip_tags($excerpt)], self::quotedSpans((string) ($issue['claim'] ?? ''))));
        foreach ($quoted as $q) {
            if (! in_array(self::sameText($q), $current, true)) {
                return false;
            }
        }

        return true;
    }

    /** Texts of 12+ characters in quotes; an apostrophe inside a word ("didn't") does not end a quote. */
    private static function quotedSpans(string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])[\'‘"“](.{12,}?)[\'’"”](?![\p{L}\p{N}])/u', $text, $m);

        return array_values(array_filter(array_map('trim', $m[1]), fn ($s) => self::sameText($s) !== ''));
    }

    /** Text compared without case, punctuation or contractions: "didn't" reads as "did not". */
    private static function sameText(string $text): string
    {
        $t = mb_strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $t = str_replace(['’', '‘'], "'", $t);
        $t = preg_replace(["/\\bwon't\\b/u", "/\\bcan't\\b/u", "/n't\\b/u", "/'re\\b/u", "/'ve\\b/u", "/'ll\\b/u", "/'m\\b/u"], ['will not', 'can not', ' not', ' are', ' have', ' will', ' am'], $t);
        $t = str_replace('cannot', 'can not', $t);
        $t = preg_replace("/(?<=\\p{L})[.'](?=\\p{L})|(?<=\\b\\p{L})\\.(?!\\p{L})/u", '', $t);   // "D.C." reads as "DC", "O'Neil" as "ONeil"

        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t)));
    }

    /** Does a finding's own explanation conclude there is nothing wrong? */
    public static function saysNoProblem(string $problem): bool
    {
        $p = mb_strtolower(trim($problem));

        return (bool) preg_match('/\bno (error|issue|problem|discrepancy|correction|change)s?( (found|needed|required))?( here)?\b\.?\s*$/u', $p)
            || (bool) preg_match('/\b(this|that|it|the claim|the article|the statement) (is|are) (fully |correctly |accurately |well[- ])?(supported|accurate|correct|consistent)( by (both |the )?sources?( \d)?)?\.?\s*$/u', $p);
    }

    /**
     * Findings numbered for the revision writer, so every correction it reports
     * can be traced back to (and verified against) a specific finding.
     */
    public static function numberedIssues(array $result): string
    {
        return collect($result['issues'] ?? [])->values()
            ->map(fn ($i, $k) => '#' . ($k + 1) . ' [' . strtoupper($i['severity']) . '] "' . $i['claim'] . '": ' . $i['problem']
                . (filled($i['fix'] ?? null) ? ' → Fix: ' . $i['fix'] : ''))
            ->implode("\n");
    }

    /**
     * Finding numbers (1-based) that may be published as reader-facing
     * corrections: a CRITICAL error in the published version where the sources
     * establish the right version (a non-empty fix). Removing an unsupported
     * detail, tightening wording or removing opinion are edits, not corrections.
     *
     * @return array<int,int>
     */
    public static function correctableIssues(array $result): array
    {
        $out = [];
        foreach (array_values($result['issues'] ?? []) as $k => $i) {
            $fix = trim((string) ($i['fix'] ?? ''));
            // A fix that only removes the claim ("Remove this claim unless it can be
            // sourced") means the sources don't settle it — that's an edit, not a
            // correction of an established fact.
            $removal = (bool) preg_match('/^(remove|delete|omit|drop|cut|strike)\b|unless (it|this) can be sourced/i', $fix);
            if (($i['severity'] ?? '') === 'critical' && $fix !== '' && ! $removal) {
                $out[] = $k + 1;
            }
        }

        return $out;
    }

    /** Critical issues formatted as revision feedback for the writer. */
    public static function feedback(array $result): string
    {
        return collect($result['issues'] ?? [])
            ->map(fn ($i) => '- [' . strtoupper($i['severity']) . '] "' . $i['claim'] . '": ' . $i['problem']
                . (filled($i['fix'] ?? null) ? ' → Fix: ' . $i['fix'] : ''))
            ->implode("\n");
    }

    /**
     * Is "needs_research" here ONLY because of unverified claims? (Claims were
     * checked and no critical error lacks a fix.) Then the writer can resolve it
     * by removing or attributing those claims — see EditorialPipeline::checkAndFix.
     */
    public static function onlyUnverified(array $result): bool
    {
        $unfixable = array_filter((array) ($result['issues'] ?? []), fn ($i) => ($i['severity'] ?? '') === 'critical' && blank(trim((string) ($i['fix'] ?? ''))));

        return ($result['verdict'] ?? null) === 'needs_research'
            && (int) ($result['claims_checked'] ?? 0) > 0
            && ! empty($result['unverified'])
            && $unfixable === [];
    }

    /** Writer instructions for claims the sources don't establish as written. */
    public static function unverifiedFeedback(array $result): string
    {
        return collect($result['unverified'] ?? [])
            ->map(fn ($claim) => '- [UNVERIFIED — remove or attribute] "' . trim((string) $claim) . '": the sources do not establish this '
                . 'as written. Remove it, or state it only exactly as a named source states it (with that source\'s link).')
            ->implode("\n");
    }

    private function result(string $verdict, array $issues, int $checked, array $conflicts, array $unverified, array $support, bool $sensitive, string $summary): array
    {
        return [
            'verdict' => $verdict,
            'claims_checked' => $checked,
            'critical' => count(array_filter($issues, fn ($i) => ($i['severity'] ?? '') === 'critical')),
            'issues' => $issues,
            'source_conflicts' => array_values($conflicts),
            'unverified' => array_values($unverified),
            'source_support' => $support,
            'sensitive' => $sensitive,
            'summary' => $summary,
            'checked_at' => now()->toIso8601String(),
            'model' => \App\Support\AiModels::factCheck(),
            'policy_version' => \App\Support\EditorialPolicy::version(),
        ];
    }
}
