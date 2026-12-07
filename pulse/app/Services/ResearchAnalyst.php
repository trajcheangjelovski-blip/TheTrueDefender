<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Setting;
use App\Support\AiModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * RESEARCH ANALYSIS (GPT-5.4 by default — AiModels::research()).
 *
 * Brave Search + ArticleFetcher find and read the coverage; this stage turns
 * those evidence packets into a structured RESEARCH PACKAGE before anything is
 * written: which ONE event this is, its dates (event / source publication /
 * update / our discovery / latest development), what is confirmed (each fact
 * tied to packets), quotes, chronology, conflicts, what is unverified, whether
 * it is genuinely new, whether it may be called breaking, and the news angle.
 * It never writes the article and must not use its own knowledge.
 *
 * Code then validates the package deterministically (dates, freshness, event
 * identity) — see assess(). The writer (gpt-5.4-mini) and the fact-checker
 * (gpt-5.4) both receive it.
 */
class ResearchAnalyst
{
    public const POLL_POPULATIONS = ['all_respondents', 'decided_voters', 'likely_voters', 'registered_voters', 'eligible_voters', 'adults', 'other'];

    public const UNIT_TYPES = ['people', 'households', 'customers', 'buildings', 'facilities', 'sites', 'missiles', 'drones', 'money', 'energy', 'distance', 'other'];

    public const NEWSWORTHINESS = ['new_event', 'new_development', 'background_explainer', 'republished_old_event', 'not_news'];

    /** Human-interest (Story of Hope): current for this many days, "republished" only after the second number. */
    public const HUMAN_INTEREST_DAYS = 7;

    public const HUMAN_INTEREST_STALE_DAYS = 14;

    public static function isHumanInterest(?string $section): bool
    {
        return $section === 'story-of-hope';
    }

    /**
     * @param array $packets SourcePacket::prepare() output (packet 1 = the story's own source)
     * @return array|null the package, or null when the research model failed (see $error)
     */
    public function analyze(AiClient $ai, Post $post, array $packets, ?string &$error = null): ?array
    {
        $model = AiModels::research();
        if (! AiModels::available($model)) {
            $error = "research model {$model} is not available to this API key";

            return null;
        }

        $tz = config('app.display_timezone', 'America/New_York');
        $now = now($tz);
        $section = (string) ($post->category?->slug ?? '');
        $sectionName = (string) ($post->category?->name ?? 'News');
        $sectionRule = self::isHumanInterest($section)
            ? "\n        SECTION: {$sectionName} — HUMAN-INTEREST, not breaking news. A good story first reported within the last "
              . self::HUMAN_INTEREST_DAYS . " days is current: use new_event (or new_development). Use republished_old_event only "
              . "when the original story is more than " . self::HUMAN_INTEREST_STALE_DAYS . " days old. breaking_eligible is always false. "
              . "An exact calendar date or a statement from the people/organizations involved is NOT required when two "
              . "independent reports agree on the story; set needs_more_research only if the core story itself cannot be confirmed."
            : "\n        SECTION: {$sectionName}.";
        $discovered = ($post->created_at ?? now())->copy()->setTimezone($tz);
        $sourcePub = $post->source_published_at?->copy()->setTimezone($tz);

        $system = <<<SYS
        You are the research desk of an American news publication. You do NOT write articles. You read the
        EVIDENCE PACKETS (live coverage retrieved minutes ago) and produce a structured research package that a
        writer will use. Use ONLY what the packets state — never your own knowledge, never fill a gap with what
        "usually" happens. If something is not in the packets, it is unknown.

        1. EVENT IDENTITY. Identify the ONE event the story is about — the event described by PACKET 1 (the story
           we found). For EVERY packet decide same_event: does it describe this same incident? Compare date,
           place, people, victims, suspects, event type and official investigation. Similar wording is NOT
           sameness: two shootings of National Guard members in Washington, D.C. on different dates are different
           events. A packet about a different incident gets same_event=false and its facts must NOT appear anywhere
           in the package. A packet that covers this event plus older background is same_event=true; its older
           material goes to background with its own date.

        2. DATES — never interchangeable:
           - event_date: when the underlying incident happened (YYYY-MM-DD; "" if no packet establishes it), and
             event_date_basis: which packet/sentence establishes it, in ONE short sentence quoting the packet's words
             (never think aloud there). When the news is a later step about an older incident (a finding, ruling,
             resignation, retirement, lawsuit, sentencing or a new report), event_date is the OLDER incident's date
             if a packet gives it (a month and year only: use the first day of that month and say so); the new step
             is the latest_development. Never compute a date from relative words such as "last month": use "".
           - each packet's own published / updated time (from its header).
           - latest_development: the newest MATERIAL change in the packets (new announcement, arrest, ruling,
             evacuation change, casualty update…) with its date, YYYY-MM-DD.
           A story published today can describe an incident from last year — that is NOT a new event.

        3. NEWSWORTHINESS — exactly one:
           new_event (happened very recently), new_development (an older story with a genuinely new, dated
           development), background_explainer (no new development; useful only as clearly-labelled background),
           republished_old_event (an old event re-reported as if new, with nothing new), not_news.
           breaking_eligible = true ONLY for a new_event or major new_development from the last few hours.
           Do not manufacture an angle; if nothing is new, say so.

        4. FACTS. confirmed_facts: each established fact with the packet numbers that state it (prefer official /
           primary packets). quotes: verbatim and CONTINUOUS (never join two remarks), with speaker, packet, the occasion (which interview or appearance) and its date YYYY-MM-DD ("" if no packet states it) — a statement made in an earlier interview is not a statement made at a later event. chronology: dated steps in order.
           MONEY: for every amount record in figures what it is (existing spending, new revenue, one-time or initial money,
           projected total), per year or in all, and from which year. When packets give different totals, check whether
           one leaves out a component the other includes (for example $4.5B existing + $3B new = $7.5B, while the official
           figure adds an initial $1B for at least $8.5B) and record the reconciliation in reconciled, naming the official
           or primary figure. A figure a packet attributes to the official source ("according to the governor's office",
           her op-ed, the agency's release) outranks another outlet's own arithmetic.
           PEOPLE: in event.who give each person's full name and current title or role exactly as the packets state it
           ("Steve Fulop (CEO, Partnership for New York City)").
           LAWS AND RULES (any story, not only politics): when a packet says what a law, regulation or policy requires
           or punishes, add it to legal (layer law_permits_or_requires, status statute_or_rule) with EVERY condition
           word for word (knowingly, intentionally, if convicted, a threshold). What an institution, court or
           prosecutor actually found or charged goes to legal too (layer what_was_found; status internal_finding,
           criminal_charge or court_ruling), with exactly what was found.
           background: older context, each with its date. conflicts: where packets disagree. unverified: claims a
           single unclear packet makes that should not be stated as fact. missing_evidence: what we would need.
           ongoing = true for developing situations (fires, evacuations, storms, investigations, trials,
           elections, emergencies) whose status can change within hours.

        5. EDITORIAL. angle: the verified reason this deserves coverage today, leading with the latest
           development. The angle and the latest_development summary keep every legal condition the packets give
           and never say anyone broke, violated or defied a law unless a court, regulator or official finding in a
           packet says so. reader_questions: what readers will want answered. needs_more_research = true when the
           event, its date or the latest development cannot be established from the packets. A story reported by
           only ONE outlet is not by itself a reason for needs_more_research: one credible outlet's own reporting may be
           written up with attribution.
           exclusive = true when the originating report (packet 1) presents itself as an exclusive or as that outlet's own
           reporting (documents it obtained, its own interviews) that no other packet has.
           sensitivity: "unconfirmed_allegation" when the story's central claim accuses a named person or organization of
           a crime, misconduct or wrongdoing and that accusation rests on the outlet's own reporting, leaked documents or
           unnamed people — NOT on charges, an arrest, a court filing or an official statement; "anonymous_sources" when
           the central claim rests on unnamed sources; "private_person" when it reports the conduct of a private individual
           (not a public official or public figure) beyond official records; otherwise "none". Charges, arrests, court
           rulings and official statements reported as such are "none".

        6. DEVELOPING NEWS (fires, attacks, storms, evacuations, investigations, emergencies): reporting changes through the day.
           - timeline: every dated step with its own kind — event (the underlying incident), official_statement (when an
             official said it), warning and siren (when a warning was received / sirens sounded), development (a material
             change), source_publication and source_update (when a packet was published or revised). Never use a
             publication or update time as the time of the event or statement. at = local date and time as the packets
             give them ("" if unknown).
           - figures: every count or measure. Record WHAT is counted (unit_type: people, households, customers,
             buildings, facilities, sites, missiles, drones, money, energy, distance, other — these are NOT
             interchangeable), the geographic scope, the as_of time or period, who asserted it, whether it is the first
             report, supplements, supersedes or is a different scope/category of an earlier figure, and its status
             (current, superseded, estimate, unverified). Two different figures are NOT a contradiction until you have
             compared scope, time, category and issuer: an earlier count of "more than 10" and a later count of "28" can
             both be right (an earlier estimate, a wider area, a different category). Use relation
             conflicts_with_same_scope ONLY when the same issuer or same scope, time and category give different values.
           - phases: when an attack or event comes in waves or stages, list each phase separately (first wave, second wave…)
             with when it began, and what each official said about THAT phase (warned: yes, no, late — warning arrived too
             late for sirens — or unknown). Reports about different phases are compatible, not contradictory.
           - claims: assertions by governments, militaries, companies or officials (including explanations such as a
             "software problem"): who asserted it and whether an independent source corroborates it. An assertion is
             attributed to its asserter, never stated as an established fact.
           A packet marked DERIVED/syndicated that was published LATER than the packet it copies can carry an updated
           figure or detail (a newer version of the same wire story): that is a later update that can supersede the
           earlier figure, not an unverified claim. Record it with the later as_of, relation supersedes, and who published
           that version. Mark a figure unverified only when no packet states it or it cannot be placed.
           Also put into conflicts only genuine disagreements, with each side attributed.

        7. POLITICAL, LEGAL AND ELECTION NEWS (elections, referendums, polls, speeches, court rulings, petitions):
           - appearances: every speech, rally, interview or press conference a story quotes, with its OWN date and location
             and how the date is known (official_record or transcript when a packet is a government schedule, release or
             transcript; news_only otherwise). One person can make separate appearances on different days: never merge them.
             When news reports seem to disagree about a date, an official record or transcript in the packets settles it:
             record the settled date and do not call it a conflict.
           - polls: for every poll the exact organization, fieldwork dates, release date, sample size, survey population
             (all_respondents, decided_voters, likely_voters, registered_voters, eligible_voters, adults), the exact question
             and options, whether undecided respondents are included, weighting, each result with its percent, the measure
             (voting_intention, expectation, approval, trust, other) and limitations. A percentage of decided voters is not a
             percentage of all respondents; an expectation ("the movement will continue") is not support for the option.
           - legal: separate what voters decide NOW, what the government says it intends to do afterward, and what the law
             actually permits or requires. Record each item's status (non_binding_referendum, binding_referendum, consultation,
             citizen_initiative, government_commitment, court_ruling, constitutional_requirement, possible_future_process) and,
             for a court matter, whether proceedings are none, ongoing or appealed. Never imply that winning a non-binding vote
             changes constitutional status. Do not predict legal outcomes.
           - petitions: organization, which initiative, signatures submitted versus officially verified (never merge them),
             the status (collected, submitted, verified, rejected, unknown), dates and the authority that counted. Separate
             petitions are separate campaigns.
           - lifecycle (scheduled events: votes, elections, rulings): the event, when it is scheduled, the stage now (preview,
             during, results_pending, preliminary_results, official_results, aftermath), when results are expected, when they
             become official and any certification step, and whether THIS story is a preview or a results report. Use only dates
             the packets give. Never present a completed event as ongoing and never state a result no packet reports.
           - reconciled: when two reports only SEEM to disagree, check whether they describe the same event, date, place,
             population, legal question and stage of a developing situation, or an earlier estimate versus a later figure. If
             they do not, list the discrepancy here with its resolution and what resolved it; put it in conflicts only when the
             evidence shows a genuine contradiction. Prefer an authoritative primary record over leaving readers uncertain.

        Today is {$now->format('l, F j, Y g:i A T')}.{$sectionRule}
        SYS;
        $system .= "\n" . \App\Support\NewsCalendar::block($now);

        // The working title was written by our own first rewrite, not by a source: it may be wrong
        // ("Last Original Navajo Code Talker", 7 Dec). Facts come from the packets only.
        $user = "STORY WE FOUND (working title written by our system, NOT a source; it may contain errors, so take no fact, "
            . "superlative or number from it): {$post->title}\nSOURCE: {$post->source_url}"
            . "\nSource published: " . ($sourcePub ? $sourcePub->format('Y-m-d g:i A T') : 'not stated')
            . "\nWe discovered it: " . $discovered->format('Y-m-d g:i A T')
            . SourcePacket::render($packets);

        $int = ['type' => 'integer'];
        $str = ['type' => 'string'];
        $strs = ['type' => 'array', 'items' => $str];
        $ints = ['type' => 'array', 'items' => $int];
        $obj = fn (array $props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];

        $data = $ai->json('research', $system, $user, [
            'event' => $obj([
                'title' => $str, 'what_happened' => $str, 'who' => $strs, 'where' => $str, 'event_type' => $str,
                'event_date' => $str, 'event_date_basis' => $str, 'ongoing' => ['type' => 'boolean'],
            ]),
            'latest_development' => $obj(['date' => $str, 'summary' => $str]),
            'newsworthiness' => ['type' => 'string', 'enum' => self::NEWSWORTHINESS],
            'breaking_eligible' => ['type' => 'boolean'],
            'packets' => ['type' => 'array', 'items' => $obj([
                'packet' => $int, 'same_event' => ['type' => 'boolean'], 'published' => $str, 'updated' => $str, 'note' => $str,
            ])],
            'confirmed_facts' => ['type' => 'array', 'items' => $obj(['fact' => $str, 'packets' => $ints])],
            'quotes' => ['type' => 'array', 'items' => $obj(['quote' => $str, 'speaker' => $str, 'packet' => $int, 'occasion' => $str, 'date' => $str])],
            'chronology' => ['type' => 'array', 'items' => $obj(['date' => $str, 'event' => $str, 'packets' => $ints])],
            'background' => ['type' => 'array', 'items' => $obj(['fact' => $str, 'packets' => $ints])],
            'timeline' => ['type' => 'array', 'items' => $obj([
                'kind' => ['type' => 'string', 'enum' => ['event', 'official_statement', 'warning', 'siren', 'development', 'source_publication', 'source_update']],
                'at' => $str, 'what' => $str, 'packets' => $ints,
            ])],
            'figures' => ['type' => 'array', 'items' => $obj([
                'label' => $str, 'value' => $str, 'number' => $str,
                'unit_type' => ['type' => 'string', 'enum' => self::UNIT_TYPES],
                'scope' => $str, 'as_of' => $str, 'asserted_by' => $str, 'packets' => $ints,
                'status' => ['type' => 'string', 'enum' => ['current', 'superseded', 'estimate', 'unverified']],
                'relation' => ['type' => 'string', 'enum' => ['first_report', 'supplements', 'supersedes', 'different_scope', 'different_category', 'conflicts_with_same_scope']],
                'note' => $str,
            ])],
            'phases' => ['type' => 'array', 'items' => $obj([
                'label' => $str, 'order' => $int, 'began' => $str, 'note' => $str,
                'statements' => ['type' => 'array', 'items' => $obj([
                    'said_by' => $str, 'statement' => $str, 'packet' => $int,
                    'warned' => ['type' => 'string', 'enum' => ['yes', 'no', 'late', 'unknown']],
                ])],
            ])],
            'claims' => ['type' => 'array', 'items' => $obj([
                'claim' => $str, 'asserted_by' => $str, 'corroborated_independently' => ['type' => 'boolean'], 'packets' => $ints,
            ])],
            'polls' => ['type' => 'array', 'items' => $obj([
                'organization' => $str, 'fieldwork' => $str, 'released' => $str, 'sample_size' => $str,
                'population' => ['type' => 'string', 'enum' => self::POLL_POPULATIONS],
                'question' => $str, 'options' => $str,
                'measure' => ['type' => 'string', 'enum' => ['voting_intention', 'expectation', 'approval', 'trust', 'other']],
                'undecided_included' => ['type' => 'boolean'], 'weighted' => $str,
                'results' => ['type' => 'array', 'items' => $obj(['label' => $str, 'percent' => $str])],
                'limitations' => $str, 'source_kind' => ['type' => 'string', 'enum' => ['primary_release', 'news_report']], 'packets' => $ints,
            ])],
            'legal' => ['type' => 'array', 'items' => $obj([
                'layer' => ['type' => 'string', 'enum' => ['voters_decide_now', 'government_intends', 'law_permits_or_requires', 'what_was_found']],
                'status' => ['type' => 'string', 'enum' => ['non_binding_referendum', 'binding_referendum', 'consultation', 'citizen_initiative', 'government_commitment', 'court_ruling', 'constitutional_requirement', 'possible_future_process', 'statute_or_rule', 'internal_finding', 'criminal_charge']],
                'statement' => $str, 'proceedings' => ['type' => 'string', 'enum' => ['none', 'ongoing', 'appealed', 'unknown']],
                'source_kind' => ['type' => 'string', 'enum' => ['official_document', 'court_decision', 'news_report']], 'packets' => $ints,
            ])],
            'petitions' => ['type' => 'array', 'items' => $obj([
                'organization' => $str, 'initiative' => $str, 'signatures_submitted' => $str, 'signatures_verified' => $str,
                'status' => ['type' => 'string', 'enum' => ['collected', 'submitted', 'verified', 'rejected', 'unknown']],
                'dates' => $str, 'authority' => $str, 'packets' => $ints,
            ])],
            'appearances' => ['type' => 'array', 'items' => $obj([
                'person' => $str, 'kind' => ['type' => 'string', 'enum' => ['speech', 'rally', 'interview', 'press_conference', 'statement', 'filing']],
                'date' => $str, 'location' => $str,
                'verified_by' => ['type' => 'string', 'enum' => ['official_record', 'transcript', 'news_only']],
                'quote_excerpt' => $str, 'packets' => $ints,
            ])],
            'lifecycle' => $obj([
                'event' => $str, 'scheduled_at' => $str,
                'stage' => ['type' => 'string', 'enum' => ['preview', 'during', 'results_pending', 'preliminary_results', 'official_results', 'aftermath', 'not_applicable']],
                'results_expected_at' => $str, 'official_results_at' => $str, 'certification' => $str,
                'article_type' => ['type' => 'string', 'enum' => ['preview', 'results_report', 'not_applicable']], 'notes' => $str,
            ]),
            'reconciled' => ['type' => 'array', 'items' => $obj([
                'discrepancy' => $str,
                'kind' => ['type' => 'string', 'enum' => ['different_event', 'different_date', 'different_population', 'different_period', 'different_stage', 'earlier_vs_later', 'different_petition', 'resolved_by_primary', 'other']],
                'resolution' => $str, 'resolved_by' => $str, 'packets' => $ints,
            ])],
            'conflicts' => $strs,
            'unverified' => $strs,
            'missing_evidence' => $strs,
            'angle' => $str,
            'reader_questions' => $strs,
            'needs_more_research' => ['type' => 'boolean'],
            'exclusive' => ['type' => 'boolean'],
            'sensitivity' => ['type' => 'string', 'enum' => \App\Support\SourcePolicy::SENSITIVITY],
        ], $model, 240, AiModels::researchEffort());

        if (! $data) {
            $error = 'research model failed: ' . ($ai->lastError() ?? 'no usable output');

            return null;
        }

        // A small local model sometimes returns no per-packet verdicts at all. Fill them in
        // deterministically instead of holding a good story: the originating report (packet 1)
        // is the story itself; another packet counts as the same event only when it names the
        // story's main subject (the first "who" entry).
        if (empty($data['packets'])) {
            $data['packets'] = self::fallbackPacketVerdicts($data, $packets);
            $data['packet_verdicts'] = 'auto';
        }

        $data['event_key'] = self::eventKey($data['event'] ?? []);
        $data['section'] = $section;
        $data['model'] = $model;
        $data['researched_at'] = now()->toIso8601String();
        $data['source_hash'] = self::sourceHash($packets);
        $data['packet_urls'] = array_values(array_map(fn ($p) => (string) ($p['url'] ?? ''), $packets));

        return $data;
    }

    /** @return array<int,array{packet:int,same_event:bool,published:string,updated:string,note:string}> */
    public static function fallbackPacketVerdicts(array $data, array $packets): array
    {
        $who = array_values(array_filter(array_map(
            fn ($w) => trim((string) preg_replace('/\s*\(.*?\)\s*/', ' ', (string) $w)),
            (array) ($data['event']['who'] ?? [])
        )));
        $subject = $who[0] ?? '';
        $out = [];
        foreach (array_values($packets) as $i => $pk) {
            $text = (string) ($pk['text'] ?? $pk['excerpt'] ?? '');
            $names = $subject !== '' && mb_strlen($subject) >= 4 && stripos($text, $subject) !== false;
            $same = $i === 0 || $names;
            $out[] = [
                'packet' => $i + 1, 'same_event' => $same,
                'published' => (string) ($pk['published'] ?? $pk['published_at'] ?? ''), 'updated' => '',
                'note' => 'auto: ' . ($i === 0 ? 'originating report' : ($names ? "names {$subject}" : "does not name {$subject}")),
            ];
        }

        return $out;
    }

    /**
     * Deterministic checks on a package (no AI): which packets to keep and
     * whether the story may proceed, and how.
     *
     * @return array{keep:array<int,int>, hold:?string, reject:?string, breaking:bool, ongoing:bool}
     */
    public static function assess(array $package, int $minKeep = 2, bool $trusted = false): array
    {
        $keep = [];
        foreach ((array) ($package['packets'] ?? []) as $p) {
            if (! empty($p['same_event'])) {
                $keep[] = (int) $p['packet'];
            }
        }
        $verifyIdentity = self::on('research_require_source_identity');
        if (! $verifyIdentity) {
            $keep = range(1, max(1, count((array) ($package['packet_urls'] ?? []))));
        }

        $news = (string) ($package['newsworthiness'] ?? '');
        $event = self::date($package['event']['event_date'] ?? null);
        $latest = self::date($package['latest_development']['date'] ?? null);
        $human = self::isHumanInterest($package['section'] ?? null);
        // Human-interest (Story of Hope) isn't breaking news: a story from the last
        // week is current, and it is only "republished" once it is over two weeks old.
        $maxDevDays = $human
            ? max(1, (int) Setting::get('max_development_age_days_hope', self::HUMAN_INTEREST_DAYS))
            : max(1, (int) Setting::get('max_development_age_days', 2));
        $recent = $latest ?? $event;
        if ($human && $news === 'republished_old_event' && $recent && $recent->gte(now()->subDays(self::HUMAN_INTEREST_STALE_DAYS)->startOfDay())) {
            $news = 'new_event';
        }

        $reject = match (true) {
            $news === 'republished_old_event' => 'Republished old event with no new development (event ' . ($event?->toDateString() ?? 'date unknown') . ').',
            $news === 'not_news' => 'The research found nothing newsworthy.',
            default => null,
        };

        $hold = match (true) {
            $reject !== null => null,
            ! in_array(1, $keep, true) => 'Research could not confirm the story\'s own source describes the identified event.',
            // The model's needs_more_research flag holds the story only when what it rests on is
            // actually missing (it was also set for side details, e.g. an unstated motive).
            // News: a dated event + a dated latest development + two agreeing kept sources is
            // what the prompt asks for; other gaps stay in missing_evidence, so the writer
            // leaves them out and the fact-check blocks them if stated. Human-interest: two
            // agreeing reports + a dated latest development are enough (no exact event date).
            // $minKeep is 1 for a single-source story from an official or established outlet (SourcePolicy).
            // $trusted: the story's own report is official or from an established outlet (Fox News, NYT, CBS…;
            // SourcePolicy, 7 Dec). Its report IS the story: gaps such as court papers or an exact date stay in
            // missing_evidence, the writer leaves them out, and the story is not held waiting for them.
            ! $trusted && ! empty($package['needs_more_research']) && ! (($human || $event) && $latest && count($keep) >= max(1, $minKeep)) => 'Research could not establish the event, its date or the latest development: '
                . implode('; ', array_slice((array) ($package['missing_evidence'] ?? []), 0, 3)),
            // Human-interest stories often give no exact date ("on a Monday"); a dated
            // latest development is enough for them. News must have an event date.
            self::on('research_require_event_date') && ! $trusted && ! $event && ! ($human && $latest) => 'No source establishes when the event happened.',
            in_array($news, ['new_event', 'new_development'], true) && self::on('research_check_latest_development')
                && (! $recent ? ! $trusted : $recent->lt(now()->subDays($maxDevDays)->startOfDay())) => 'The latest verified development ('
                . ($recent?->toDateString() ?? 'undated') . ") is older than {$maxDevDays} day(s) — not current news.",
            default => null,
        };

        // A misleading "breaking" label is removed, never published.
        $breaking = ! $human && ! empty($package['breaking_eligible']) && in_array($news, ['new_event', 'new_development'], true)
            && $latest && $latest->gte(now()->subHours(12)->startOfDay());

        return [
            'keep' => $keep,
            'hold' => $hold,
            'reject' => $reject,
            'breaking' => $breaking,
            'ongoing' => ! empty($package['event']['ongoing']),
        ];
    }

    /** "2026-10-19|washington-dc|shooting" — the event's identity for duplicate detection. */
    public static function eventKey(array $event): string
    {
        $date = self::date($event['event_date'] ?? null)?->toDateString() ?? 'undated';
        $place = Str::slug(Str::limit((string) ($event['where'] ?? ''), 40, ''));
        $type = Str::slug(Str::limit((string) ($event['event_type'] ?? ''), 30, ''));

        return "{$date}|{$place}|{$type}";
    }

    public static function sourceHash(array $packets): string
    {
        return md5(collect($packets)->map(fn ($p) => ($p['url'] ?? '') . ':' . strlen((string) ($p['text'] ?? '')))->sort()->implode('|'));
    }

    /** Short identity block for the fact-checker. */
    public static function identityBlock(array $p): string
    {
        $e = (array) ($p['event'] ?? []);

        return 'Event: ' . ($e['title'] ?? '') . "\nWhat happened: " . ($e['what_happened'] ?? '')
            . "\nWhere: " . ($e['where'] ?? '') . "\nWho: " . implode('; ', (array) ($e['who'] ?? []))
            . "\nEvent date: " . (($e['event_date'] ?? '') ?: 'not established')
            . "\nLatest development (" . (($p['latest_development']['date'] ?? '') ?: 'undated') . '): ' . ($p['latest_development']['summary'] ?? '')
            . "\nNewsworthiness: " . ($p['newsworthiness'] ?? '');
    }

    /** The verified package as the writer sees it (facts carry their packet numbers). */
    public static function writerBlock(array $p): string
    {
        $lines = fn (array $rows, callable $fmt) => collect($rows)->map($fmt)->filter()->implode("\n");
        $pk = fn ($ids) => $ids ? ' [packet ' . implode(', ', (array) $ids) . ']' : '';

        return self::identityBlock($p)
            . "\nNews angle: " . ($p['angle'] ?? '')
            . "\n\nCONFIRMED FACTS (state only these as fact):\n" . $lines((array) ($p['confirmed_facts'] ?? []), fn ($f) => '- ' . ($f['fact'] ?? '') . $pk($f['packets'] ?? []))
            . "\n\nQUOTES (verbatim):\n" . $lines((array) ($p['quotes'] ?? []), fn ($q) => '- "' . ($q['quote'] ?? '') . '" — ' . ($q['speaker'] ?? '')
                . (filled($q['occasion'] ?? null) || filled($q['date'] ?? null) ? ' (' . trim(($q['occasion'] ?? '') . ' ' . ($q['date'] ?? '')) . ')' : '') . $pk([$q['packet'] ?? null]))
            . "\n\nCHRONOLOGY:\n" . $lines((array) ($p['chronology'] ?? []), fn ($c) => '- ' . ($c['date'] ?? '') . ': ' . ($c['event'] ?? '') . $pk($c['packets'] ?? []))
            . "\n\nBACKGROUND (older — always give its date, never present as new):\n" . $lines((array) ($p['background'] ?? []), fn ($b) => '- ' . ($b['fact'] ?? '') . $pk($b['packets'] ?? []))
            . "\n\nCONFLICTS (attribute each version):\n" . $lines((array) ($p['conflicts'] ?? []), fn ($c) => '- ' . $c)
            . "\n\nUNVERIFIED (do NOT state as fact; omit or attribute exactly):\n" . $lines((array) ($p['unverified'] ?? []), fn ($c) => '- ' . $c)
            . self::developingBlock($p);
    }

    /**
     * Timeline, figures, phases and official claims of a developing story — for the writer and the fact-checker.
     * Empty for packages without them (older records, simple stories).
     */
    public static function developingBlock(array $p): string
    {
        $out = '';
        $pk = fn ($ids) => $ids ? ' [packet ' . implode(', ', (array) $ids) . ']' : '';
        if (! empty($p['timeline'])) {
            $out .= "\n\nTIMELINE (an event time, a statement time and a publication time are different things):\n"
                . collect($p['timeline'])->map(fn ($t) => '- [' . ($t['kind'] ?? '') . '] ' . (($t['at'] ?? '') ?: 'time unknown') . ': ' . ($t['what'] ?? '') . $pk($t['packets'] ?? []))->implode("\n");
        }
        if (! empty($p['figures'])) {
            $out .= "\n\nFIGURES (compare scope, time and category before calling two figures a conflict; people, households, customers, buildings, facilities and sites are NOT interchangeable; state a superseded figure only as an earlier one):\n"
                . collect($p['figures'])->map(fn ($f) => '- ' . ($f['label'] ?? '') . ': ' . ($f['value'] ?? '') . ' [' . ($f['unit_type'] ?? '') . '; scope: ' . (($f['scope'] ?? '') ?: 'not stated')
                    . '; as of ' . (($f['as_of'] ?? '') ?: 'time not stated') . '; asserted by ' . (($f['asserted_by'] ?? '') ?: 'unclear') . '; ' . ($f['status'] ?? '') . '; ' . ($f['relation'] ?? '') . ']'
                    . (filled($f['note'] ?? null) ? ' ' . $f['note'] : '') . $pk($f['packets'] ?? []))->implode("\n");
            $notes = self::figureNotes($p);
            if ($notes) {
                $out .= "\nHOW THE FIGURES RELATE (computed): " . collect($notes)->map(fn ($n) => $n['why'])->implode(' | ');
            }
        }
        if (! empty($p['phases'])) {
            $out .= "\n\nPHASES / WAVES (statements about different phases are compatible; report each phase on its own terms):\n"
                . collect($p['phases'])->sortBy('order')->map(function ($ph) use ($pk) {
                    $lines = collect($ph['statements'] ?? [])->map(fn ($s) => '    · ' . ($s['said_by'] ?? '') . ' [' . ($s['warned'] ?? 'unknown') . ']: ' . ($s['statement'] ?? '') . $pk([$s['packet'] ?? null]))->implode("\n");

                    return '- ' . ($ph['label'] ?? '') . (filled($ph['began'] ?? null) ? ' (began ' . $ph['began'] . ')' : '') . (filled($ph['note'] ?? null) ? ': ' . $ph['note'] : '') . ($lines !== '' ? "\n" . $lines : '');
                })->implode("\n");
            foreach (self::phaseConflicts($p) as $c) {
                $out .= "\nGENUINE DISAGREEMENT in " . $c['phase'] . ': ' . $c['why'];
            }
        }
        if (! empty($p['claims'])) {
            $out .= "\n\nOFFICIAL CLAIMS (attribute to the asserter; not established fact unless independently corroborated):\n"
                . collect($p['claims'])->map(fn ($c) => '- ' . ($c['asserted_by'] ?? '') . ': ' . ($c['claim'] ?? '') . (! empty($c['corroborated_independently']) ? ' [independently corroborated]' : ' [not independently corroborated]') . $pk($c['packets'] ?? []))->implode("\n");
        }

        return $out . self::politicalBlock($p);
    }

    /** Polls, legal layers, petitions, appearances, event lifecycle and reconciled discrepancies. Empty when the package has none. */
    public static function politicalBlock(array $p): string
    {
        $out = '';
        $pk = fn ($ids) => $ids ? ' [packet ' . implode(', ', (array) $ids) . ']' : '';
        if (! empty($p['polls'])) {
            $out .= "\n\nPOLLS (state each percentage for ITS population and measure only: decided voters are not all respondents; an expectation is not support):\n"
                . collect($p['polls'])->map(function ($x) use ($pk) {
                    $res = collect($x['results'] ?? [])->map(fn ($r) => ($r['label'] ?? '') . ' ' . ($r['percent'] ?? ''))->implode('; ');

                    return '- ' . ($x['organization'] ?? '?') . ' (fieldwork ' . (($x['fieldwork'] ?? '') ?: 'not stated') . '; released ' . (($x['released'] ?? '') ?: 'not stated')
                        . '; n=' . (($x['sample_size'] ?? '') ?: 'not stated') . '; population: ' . ($x['population'] ?? '') . '; measure: ' . ($x['measure'] ?? '')
                        . '; undecided ' . (! empty($x['undecided_included']) ? 'included' : 'excluded') . '; weighted: ' . (($x['weighted'] ?? '') ?: 'unknown') . ') question: "'
                        . ($x['question'] ?? '') . '"' . (filled($x['options'] ?? null) ? ' options: ' . $x['options'] : '') . ' => ' . $res
                        . (filled($x['limitations'] ?? null) ? ' | limits: ' . $x['limitations'] : '') . ' | ' . ($x['source_kind'] ?? '') . $pk($x['packets'] ?? []);
                })->implode("\n");
        }
        if (! empty($p['legal'])) {
            $out .= "\n\nLEGAL STATUS (keep the three layers apart; a non-binding vote does not change constitutional status by itself; never predict outcomes):\n"
                . collect($p['legal'])->map(fn ($l) => '- [' . ($l['layer'] ?? '') . ' / ' . ($l['status'] ?? '') . ' / proceedings: ' . ($l['proceedings'] ?? 'unknown') . '] ' . ($l['statement'] ?? '') . ' (' . ($l['source_kind'] ?? '') . ')' . $pk($l['packets'] ?? []))->implode("\n");
        }
        if (! empty($p['petitions'])) {
            $out .= "\n\nPETITIONS (submitted is not verified; separate petitions are separate campaigns):\n"
                . collect($p['petitions'])->map(fn ($x) => '- ' . ($x['organization'] ?? '') . ' / ' . ($x['initiative'] ?? '') . ': submitted ' . (($x['signatures_submitted'] ?? '') ?: 'not stated')
                    . ', verified ' . (($x['signatures_verified'] ?? '') ?: 'not stated') . ' (' . ($x['status'] ?? '') . '; ' . (($x['authority'] ?? '') ?: 'authority not stated') . '; ' . ($x['dates'] ?? '') . ')' . $pk($x['packets'] ?? []))->implode("\n");
        }
        if (! empty($p['appearances'])) {
            $out .= "\n\nAPPEARANCES (each has its own date and place; a person can make separate appearances; an official record settles a date, so do not tell readers that reports differ when it does):\n"
                . collect($p['appearances'])->map(fn ($a) => '- ' . ($a['person'] ?? '') . ' ' . ($a['kind'] ?? '') . ' on ' . (($a['date'] ?? '') ?: 'date unknown') . ' in ' . (($a['location'] ?? '') ?: 'place unknown')
                    . ' [date known from: ' . ($a['verified_by'] ?? '') . ']' . (filled($a['quote_excerpt'] ?? null) ? ' said: "' . $a['quote_excerpt'] . '"' : '') . $pk($a['packets'] ?? []))->implode("\n");
            foreach (self::appearanceNotes($p) as $n) {
                $out .= "\nNOTE: " . $n;
            }
        }
        if (! empty($p['lifecycle']['event'])) {
            $l = $p['lifecycle'];
            $out .= "\n\nEVENT LIFECYCLE: " . $l['event'] . '; scheduled ' . (($l['scheduled_at'] ?? '') ?: 'unknown') . '; stage when researched: ' . ($l['stage'] ?? '')
                . '; results expected ' . (($l['results_expected_at'] ?? '') ?: 'unknown') . '; official results ' . (($l['official_results_at'] ?? '') ?: 'unknown')
                . (filled($l['certification'] ?? null) ? '; ' . $l['certification'] : '') . '; this story is a ' . ($l['article_type'] ?? '')
                . '. Never present a completed event as ongoing; never state a result no packet reports. Stage now: ' . (\App\Support\EventLifecycle::stageNow($p) ?? 'unknown') . '.';
        }
        if (! empty($p['reconciled'])) {
            $out .= "\n\nRECONCILED DISCREPANCIES (reports that only seemed to disagree; use the resolution, do not tell readers they conflict):\n"
                . collect($p['reconciled'])->map(fn ($r) => '- [' . ($r['kind'] ?? '') . '] ' . ($r['discrepancy'] ?? '') . ' => ' . ($r['resolution'] ?? '') . ' (resolved by ' . (($r['resolved_by'] ?? '') ?: 'reasoning') . ')' . $pk($r['packets'] ?? []))->implode("\n");
        }

        return $out;
    }

    /**
     * Separate appearances by the same person (different dates or places) are not a conflict; when one of them is known
     * from an official record or transcript, the date is settled.
     *
     * @return array<int,string>
     */
    public static function appearanceNotes(array $package): array
    {
        $by = [];
        foreach ((array) ($package['appearances'] ?? []) as $a) {
            $by[mb_strtolower(trim((string) ($a['person'] ?? '')))][] = $a;
        }
        $out = [];
        foreach ($by as $person => $list) {
            $dates = array_unique(array_filter(array_map(fn ($a) => trim((string) ($a['date'] ?? '')), $list)));
            if (count($dates) >= 2) {
                $out[] = ucfirst($person) . ' made separate appearances on ' . implode(' and ', $dates) . ': reports of different dates describe different events, not a conflict.';
            }
            foreach ($list as $a) {
                if (in_array($a['verified_by'] ?? '', ['official_record', 'transcript'], true)) {
                    $out[] = 'The date of ' . ($a['person'] ?? 'the') . ' ' . ($a['kind'] ?? 'appearance') . ' (' . ($a['date'] ?? '') . ', ' . ($a['location'] ?? '') . ') is settled by an official record or transcript.';
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Deterministic reading of the package's figures: same unit_type pairs are compared by scope, time and issuer.
     * Different scope or category = compatible; same scope, later time = supersedes; same scope, same time and
     * different values = genuine conflict. Unknown times are never called a conflict.
     *
     * @return array<int,array{status:string,why:string,a:array,b:array}>
     */
    public static function figureNotes(array $package): array
    {
        $figs = array_values((array) ($package['figures'] ?? []));
        $out = [];
        for ($i = 0; $i < count($figs); $i++) {
            for ($j = $i + 1; $j < count($figs); $j++) {
                [$a, $b] = [$figs[$i], $figs[$j]];
                $na = self::num($a['number'] ?? ($a['value'] ?? ''));
                $nb = self::num($b['number'] ?? ($b['value'] ?? ''));
                if (($a['unit_type'] ?? '') !== ($b['unit_type'] ?? '') || $na === null || $nb === null || $na == $nb) {
                    continue;
                }
                $sa = self::norm($a['scope'] ?? '');
                $sb = self::norm($b['scope'] ?? '');
                $ta = self::norm($a['as_of'] ?? '');
                $tb = self::norm($b['as_of'] ?? '');
                $label = ($a['value'] ?? '') . ' and ' . ($b['value'] ?? '');
                if ($sa !== '' && $sb !== '' && $sa !== $sb) {
                    $out[] = ['status' => 'compatible', 'a' => $a, 'b' => $b, 'why' => "{$label} cover different areas ({$a['scope']} / {$b['scope']}): compatible"];
                } elseif ($ta !== '' && $tb !== '' && $ta !== $tb) {
                    $out[] = ['status' => 'supersedes', 'a' => $a, 'b' => $b, 'why' => "{$label} are from different times ({$a['as_of']} / {$b['as_of']}): the later one supersedes or supplements the earlier, not a contradiction"];
                } elseif ($ta === '' || $tb === '') {
                    $out[] = ['status' => 'unclear', 'a' => $a, 'b' => $b, 'why' => "{$label}: time of at least one figure not stated; do not call them contradictory, attribute each"];
                } else {
                    $out[] = ['status' => 'conflict', 'a' => $a, 'b' => $b, 'why' => "{$label} describe the same scope and time but differ (" . ($a['asserted_by'] ?? '?') . ' / ' . ($b['asserted_by'] ?? '?') . '): genuine disagreement, attribute each'];
                }
            }
        }

        return $out;
    }

    /**
     * Within ONE phase of an attack, a source saying "warned: yes" and another "warned: no" genuinely conflict.
     * "late" (a warning that came too late for sirens) is compatible with "no warning of the first wave" and with a
     * later wave having been warned; different phases never conflict.
     *
     * @return array<int,array{phase:string,why:string}>
     */
    public static function phaseConflicts(array $package): array
    {
        $out = [];
        foreach ((array) ($package['phases'] ?? []) as $ph) {
            $yes = collect($ph['statements'] ?? [])->where('warned', 'yes')->pluck('said_by')->all();
            $no = collect($ph['statements'] ?? [])->where('warned', 'no')->pluck('said_by')->all();
            if ($yes && $no) {
                $out[] = ['phase' => (string) ($ph['label'] ?? 'a phase'), 'why' => implode(', ', $yes) . ' say a warning was received; ' . implode(', ', $no) . ' say none was. Attribute both.'];
            }
        }

        return $out;
    }

    private static function num(mixed $v): ?float
    {
        $v = strtolower(trim((string) $v));
        if ($v === '') {
            return null;
        }
        if (preg_match('/half\s+a?\s*-?\s*million|half-million/', $v)) {
            return 500000.0;
        }
        if (preg_match('/(\d[\d,]*(?:\.\d+)?)\s*(thousand|million|billion)?/', $v, $m)) {
            $n = (float) str_replace(',', '', $m[1]);

            return $n * (['thousand' => 1e3, 'million' => 1e6, 'billion' => 1e9][$m[2] ?? ''] ?? 1);
        }

        return null;
    }

    private static function norm(mixed $v): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $v)));
    }

    private static function date(mixed $value): ?Carbon
    {
        try {
            return filled($value) ? Carbon::parse((string) $value)->startOfDay() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function on(string $key): bool
    {
        return (bool) (int) Setting::get($key, '1');
    }
}
