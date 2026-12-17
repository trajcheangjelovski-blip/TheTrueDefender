<?php

namespace App\Services;

use App\Models\Post;
use App\Models\PostRevision;
use App\Models\Setting;
use App\Support\EditorialPolicy;
use App\Support\PublishGate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * THE NEWSROOM PIPELINE — every AI-written or AI-rewritten article goes through
 * here, so the same editorial policy and checks apply to scheduled jobs, the
 * breaking fast lane, queue workers and manual commands alike.
 *
 *   2. research   — the story's own source + independent coverage (WebResearcher),
 *                   ranked wire/official first, with publisher/date/access records
 *   3. validation — too little evidence ⇒ the story is not written at all
 *   4. writing    — Rewriter::writeArticle() under EditorialPolicy
 *   5. fact-check — FactChecker (separate call, sources only)
 *   7. revision   — targeted fix passes (setting max_fix_passes), each re-checked
 *   6. quality    — PublishGate originality rules (repetition, stock phrases, …)
 *   9. records    — policy_version, fact_check, review_status, ai_usage, sources
 *
 * New stories publish automatically only with review_status "ready" (PublishGate
 * enforces it). Revisions of published articles are saved as PostRevision drafts
 * and never touch the live article until an editor applies them.
 */
class EditorialPipeline
{
    public function __construct(
        private Rewriter $rewriter,
        private FactChecker $checker,
        private WebResearcher $researcher,
        private ArticleFetcher $fetcher,
        private SeoOptimizer $seo,
    ) {}

    /**
     * Stages 2-9 for a NEW story (a queued draft). Returns null when the draft
     * was written and recorded (check $post->review_status), or a reason it was
     * left unwritten (e.g. not enough independent sources yet).
     */
    public function processDraft(Post $post, int $minSources): ?string
    {
        $sources = $this->gatherSources($post, max(0, (int) Setting::get('max_sources_per_post', 4)));
        // One source is enough when the story's own report is official or from an established
        // outlet (SourcePolicy, 7 Dec): it is then written with attribution. Others need $minSources.
        $required = \App\Support\SourcePolicy::requiredSources($post, $minSources);
        $editorApproved = ($post->research_package['verification']['decision'] ?? null) === 'approved_manual';
        $trusted = $editorApproved || \App\Support\SourcePolicy::trusted($post);
        // A rewrite after a fact-check hold: the writer gets that check's findings up front.
        $previousFindings = StorySynthesizer::previousFindings($post);
        // Too little coverage yet: hold as needs_research; posts:reverify checks for new coverage
        // with a free web search (no AI) a few times, and only a new source sends it back to the AI.
        // Left unmarked it counted as "the story in progress" and stopped all new stories (6 Dec).
        if (count($sources) < $required) {
            return $this->holdForResearch($post, new AiClient(maxCalls: 0), WebResearcher::$requests, 'only ' . count($sources) . " usable source(s) (need {$required})");
        }

        // Not enough credible evidence: say so now, before any paid writing call.
        $assessment = SourcePacket::assess($sources);
        if (! $assessment['sufficient'] && $required >= 2) {
            return $this->holdForResearch($post, new AiClient(maxCalls: 0), WebResearcher::$requests, 'needs reporting: ' . implode(' ', $assessment['reasons']));
        }

        $ai = new AiClient;
        $braveBefore = WebResearcher::$requests;

        // ── RESEARCH (gpt-5.4): one event, its dates, verified facts — before writing ──
        $packets = SourcePacket::prepare(array_slice($sources, 0, 5), (string) $post->title);
        $package = $this->researchPackage($ai, $post, $packets, $why);
        if (! $package) {
            return $this->holdForResearch($post, $ai, $braveBefore, 'research stage failed: ' . $why);
        }
        $check = ResearchAnalyst::assess($package, $required, $trusted);
        $package['assessment'] = $check;
        // FinalCheck re-assesses before publishing with these same rules (7 Dec: it used the strict defaults and
        // held every trusted-outlet story the pipeline had chosen to write, after all its AI work).
        $package['assessment_params'] = ['min_keep' => $required, 'trusted' => $trusted];

        // Only sources about THIS event go any further.
        $sources = array_values(array_filter($packets, fn ($p, $i) => in_array($i + 1, $check['keep'], true), ARRAY_FILTER_USE_BOTH));
        $post->forceFill([
            'research_package' => $package,
            'event_key' => $package['event_key'],
            'event_date' => ($d = $package['event']['event_date'] ?? null) && strtotime($d) ? date('Y-m-d', strtotime($d)) : null,
        ]);
        // A "breaking" label the research doesn't support is removed, never published.
        if ($post->is_breaking && ! $check['breaking'] && (bool) (int) Setting::get('block_misleading_breaking', '1')) {
            $post->forceFill(['is_breaking' => false, 'breaking_until' => null]);
        }

        if ($check['reject']) {
            return $this->holdForResearch($post, $ai, $braveBefore, $check['reject'], 'rejected');
        }
        if ($check['hold']) {
            return $this->holdForResearch($post, $ai, $braveBefore, $check['hold']);
        }
        if ($duplicate = $this->sameEventAlreadyCovered($post, $package)) {
            return $this->holdForResearch($post, $ai, $braveBefore, $duplicate, 'rejected');
        }
        if ($failed = \App\Support\SameEvent::alreadyFailed($post, $package)) {
            return $this->holdForResearch($post, $ai, $braveBefore, $failed['reason'], 'rejected');
        }
        // Copies and syndication of one report count once (SourceRelations); then the source policy decides.
        $independent = SourcePacket::assess($sources)['sufficient'] ? max(2, \App\Support\SourceRelations::independentCount($sources)) : min(1, count($sources));
        $verification = \App\Support\SourcePolicy::decide($post, $package, $independent, $minSources, $editorApproved);
        $package['verification'] = $verification;
        $post->forceFill(['research_package' => $package]);
        if ($verification['decision'] === 'manual_review') {
            return $this->holdForResearch($post, $ai, $braveBefore, $verification['reason'], 'manual_review');
        }
        if (! in_array($verification['decision'], ['verified', 'approved_official', 'approved_exclusive', 'approved_single', 'approved_manual'], true)) {
            return $this->holdForResearch($post, $ai, $braveBefore, 'after removing sources about other incidents, too few independent sources remain');
        }

        // Old news is not news: when even the NEWEST dated source is over a week old, hold it
        // (an Oct. 31 story ran as new on Dec. 7). Setting max_source_age_days, 0 = off.
        $maxSourceDays = (float) \App\Models\Setting::get('max_source_age_days', 7);
        if ($maxSourceDays > 0 && ($age = \App\Support\DraftCheck::newestSourceAgeDays($sources)) !== null && $age > $maxSourceDays) {
            return $this->holdForResearch($post, $ai, $braveBefore, sprintf('the newest source is %.0f days old (limit %s days): old news must not be published as new', $age, rtrim(rtrim(number_format($maxSourceDays, 1), '0'), '.')));
        }
        // ── WRITING (gpt-5.4-mini) from the verified package ──
        // A trusted outlet's story is always written: from what it and the other kept outlets report, with a
        // headline that claims no more than that (never held as "needs reporting" for missing extras).
        $brief = ['title' => $post->title, 'category' => $post->category?->name ?? 'News', 'sources' => $sources, 'allow_needs_reporting' => ! $trusted, 'research' => $package,
            'single_source' => $verification['decision'] === 'verified' ? null : $verification,
            'previous_findings' => $previousFindings,
            // The publication floor, to be met from the verified research (Story of Hope = human-interest floor).
            'min_words' => PublishGate::minWords($post->category?->slug === 'story-of-hope' ? 'human_interest' : null, (bool) $post->is_breaking)];
        $draft = $this->rewriter->writeArticle($ai, 'new', $brief);
        if (! $draft) {
            return $this->holdForResearch($post, $ai, $braveBefore, 'the writer produced nothing usable'
                . (Rewriter::$lastReject ? ' — ' . Rewriter::$lastReject : ''), null);
        }
        if (! empty($draft['needs_reporting'])) {
            return $this->holdForResearch($post, $ai, $braveBefore, 'needs reporting: ' . implode(' ', $draft['reporting_gaps']));
        }

        // ── INDEPENDENT FACT-CHECK (gpt-5.4) against the sources and the package ──
        [$draft, $fc] = $this->checkAndFix($ai, $draft, $sources, null, $post, $package);

        // ── OPENAI EDITOR (optional, gpt-5.4; App\Services\OpenAiEditor) ──
        // Ollama stays the writer. The editor approves, corrects (each fact proven by a source quote), asks Laravel
        // for up to two SearXNG searches, or holds. If OpenAI can't review (no key, budget, outage, cooldown) the
        // local result stands.
        // 17 Dec 2026: the editor improves a story the local check passed; it does not stop it (unless the admin
        // setting openai_editor_can_block is on). On 16 Dec, 11:24-15:00, every story it saw was held: a concern sent
        // the passed draft back into a rewrite loop (#804 reviewed four times), and a correction triggered a full new
        // local fact-check that found something else. Now: a correction is kept only if the local re-check passes,
        // else the passed local draft is published; an unsettled concern is recorded for the editor, not a hold;
        // one review per story.
        $canBlock = \App\Support\EditorSettings::canBlock();
        try {
            $review = \App\Support\EditorSettings::enabled() && $fc['verdict'] === 'ready' && ($canBlock || ! self::alreadyReviewed($post))
                ? app(OpenAiEditor::class)->review($ai, $post, $draft, $sources, $fc) : null;
        } catch (\Throwable $e) {
            // Whatever breaks inside the optional editor, the local pipeline carries on (Ollama stays primary).
            $review = null;
            \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: OpenAI editor error, continuing locally — " . \Illuminate\Support\Str::limit($e->getMessage(), 200));
        }
        if ($review !== null) {
            $post->forceFill(['research_package' => ['openai_editor' => $review['report']] + (array) $post->research_package]);
            if ($review['outcome'] === 'held' && $canBlock) {
                return $this->holdForResearch($post, $ai, $braveBefore, 'OpenAI editor: ' . ($review['reason'] ?: $review['reason_code']), 'manual_review');
            }
            if (in_array($review['outcome'], ['held', 'sent_back'], true) && ! $canBlock) {
                // The local draft passed its check: it goes out as it would without OpenAI; the concern stays on the
                // story (research_package.openai_editor) and in the monitor for an editor to look at.
                \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: OpenAI editor {$review['outcome']} ({$review['reason_code']}); "
                    . 'publishing the locally checked draft, concern recorded for the editor');
            } elseif ($review['outcome'] === 'sent_back') {
                $fc = OpenAiEditor::concernsAsFactCheck($fc, $review['concerns']);
                \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: OpenAI editor concern sent back to the local model ({$review['reason_code']})");
            } elseif ($review['outcome'] === 'corrected' && ! $canBlock && ! \App\Support\EditorSettings::localRecheck()) {
                // 17 Dec 2026: no second full local fact-check (3-8 minutes on Ollama per story). Code already proved
                // each fact edit with a source quote and kept style edits from adding names, numbers or quotes
                // (SourceEditor::apply); the draft before them passed the local check.
                $draft = $review['draft'];
                $sources = array_merge($sources, $review['added_sources']);
                $fc = ['openai_corrected' => true] + $fc;
                \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: OpenAI corrections applied (source-checked in code, no local re-check)");
            } elseif ($review['outcome'] === 'corrected') {
                $recheck = $this->checker->check($ai, $review['draft']['headline'], $review['draft']['body'], array_merge($sources, $review['added_sources']), null, false, $package,
                    (string) ($review['draft']['excerpt'] ?? ''), (string) ($review['draft']['social_text'] ?? ''));
                if ($recheck['verdict'] === 'ready' || $canBlock) {
                    $draft = $review['draft'];
                    $sources = array_merge($sources, $review['added_sources']);   // sources a correction relies on
                    $fc = $recheck;
                } else {
                    // The local check passed the draft before; a new run on the corrected one did not. Publish the passed one.
                    $top = collect($recheck['issues'] ?? [])->where('severity', 'critical')->pluck('problem')->take(1)->implode(' ');
                    $post->forceFill(['research_package' => ['openai_editor' => $review['report'] + ['correction_not_used' => 'the local re-check of the corrected draft failed: ' . mb_substr($top ?: $recheck['verdict'], 0, 300)]]
                        + (array) $post->research_package]);
                    \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: OpenAI correction not used (local re-check {$recheck['verdict']}); publishing the locally checked draft");
                }
            }
        }

        $finalBody = \App\Support\SourcePolicy::nameOutlet($draft['body'], $verification);
        // FAQs: under writer v2 they are written with the article from its finished body; otherwise they date from
        // the first quick rewrite at ingest. Either way only answers the checked body supports are kept.
        $faqs = array_key_exists('faqs', $draft) ? $draft['faqs'] : $post->faqs;
        if ($dropped = \App\Support\EditorialStandards::faqProblems(array_values((array) $faqs), $finalBody)) {
            \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: dropped " . count($dropped) . ' FAQ(s): ' . implode(' ', $dropped));
        }
        // Social post from the same call (v2). An empty one stays as it was; Publisher replaces a missing or broken one.
        if (filled($draft['social_text'] ?? null)) {
            $post->forceFill(['social_text' => $draft['social_text']]);
        }
        $post->forceFill([
            'title' => $draft['headline'] ?: $post->title,      // slug was set at ingest and does not change
            'excerpt' => $draft['excerpt'] ?: $post->excerpt,
            'body' => $finalBody,
            'faqs' => \App\Support\EditorialStandards::checkedFaqs($faqs, $finalBody),
            'takeaways' => \App\Support\ArticleSections::takeaways($draft['takeaways'] ?? []),
            'meta_title' => self::safeMeta($draft['meta_title'] ?? '', $draft, $post->meta_title ?: \App\Support\MetaTitle::fit((string) $draft['headline'])),
            'meta_description' => self::safeMeta($draft['meta_description'] ?? '', $draft, $post->meta_description ?: \Illuminate\Support\Str::limit((string) ($draft['excerpt'] ?? ''), 160)),
            'sources' => $this->sourceRecords($sources, $fc),
            'story_type' => $draft['story_type'],
            'policy_version' => EditorialPolicy::version(),
            'fact_check' => $fc,
            'review_status' => $fc['verdict'],
            'ai_usage' => $ai->usage() + ['brave_requests' => WebResearcher::$requests - $braveBefore],
            'web_researched_at' => now(),
        ])->save();

        try {
            $this->seo->optimizePost($post);
        } catch (\Throwable) {
        }

        // Still failing after the one automatic rewrite (StorySynthesizer::fixableFactCheck): an editor decides.
        // It is never published automatically, and it no longer waits silently until it expires.
        if ($fc['verdict'] !== 'ready' && \Illuminate\Support\Facades\Cache::has("fc-retry:{$post->id}")) {
            $pkg = (array) $post->research_package;
            $top = collect($fc['issues'] ?? [])->where('severity', 'critical')->pluck('problem')->take(2)->implode(' ');
            $pkg['hold_reason'] = 'Fact-check still failed after one automatic rewrite: ' . ($top ?: $fc['verdict']);
            $post->forceFill(['review_status' => 'manual_review', 'research_package' => $pkg])->save();
        }
        // Editorial scorecard (deterministic): stored with the fact-check and logged. A critical failure
        // blocks publication whatever the overall score (PublishGate::scorecard).
        $card = PublishGate::scorecard($post->refresh());
        $post->forceFill(['fact_check' => ['scorecard' => $card] + (array) $post->fact_check])->saveQuietly();

        \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: {$post->review_status} ({$fc['critical']} critical, {$ai->usage()['calls']} AI calls) · scorecard "
            . "{$card['score']}/100" . ($card['blocked'] ? ' BLOCKED: ' . implode(', ', $card['critical_failed']) : '')
            . ($card['failed'] ? ' · failed: ' . implode(', ', $card['failed']) : '')
            . (($gate = array_keys(PublishGate::failures($post))) ? ' · publish gate: ' . implode(', ', $gate) : ' · publish gate: pass'));

        // Verified but still under the floor (breaking or regular): ONE expand pass
        // from the story's own verified sources, re-checked; the longer version is
        // kept only if it is "ready" AND long enough.
        $floor = PublishGate::minWords($post->story_type, (bool) $post->is_breaking);
        if ($fc['verdict'] === 'ready' && str_word_count(strip_tags((string) $post->body)) < $floor
            && \Illuminate\Support\Facades\Cache::add(self::expandFlag($post), 1, now()->addHours(6))) {
            $why = $this->expandToLength($post->refresh(), $floor);
            \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: " . ($why ?? 'expanded to length and re-checked'));
        }

        return null;
    }

    /**
     * Stages 2-9 for a PUBLISHED article: produce a revision draft for editorial
     * approval. The live article is not modified.
     */
    public function reviseExisting(Post $post): PostRevision
    {
        return $this->reviseWithSources($post, $this->gatherSources($post, 5), new AiClient);
    }

    /**
     * The revision pipeline on a given, already-fetched source list (evidence packets chosen
     * by an editor instead of found by search). $opts: note (editor note for the writer),
     * opinion (labeled opinion column), skip_original_check (saves one paid request).
     */
    public function reviseWithSources(Post $post, array $sources, AiClient $ai, array $opts = []): PostRevision
    {
        // The exact publication moment, so "later" developments can be told apart.
        $asOf = optional($post->published_at)->copy()?->setTimezone(config('app.display_timezone', 'America/New_York'))->format('l, F j, Y, g:i A T');
        $current = trim(preg_replace("/\n{3,}/", "\n\n", strip_tags(str_replace(['</p>', '</h2>'], ["</p>\n\n", "</h2>\n"], (string) $post->body))));

        $make = fn (string $status, array $extra = []) => PostRevision::create($extra + [
            'post_id' => $post->id,
            'status' => $status,
            'policy_version' => EditorialPolicy::version(),
            'title' => $post->title,
            'body' => (string) $post->body,
            'snapshot' => PostRevision::snapshotOf($post),
            'ai_usage' => $ai->usage(),
        ]);

        if (! $sources) {
            return $make('needs_research', ['change_log' => ['summary' => 'No source evidence could be retrieved to verify this article.']]);
        }
        $sources = self::markLaterSources($sources, $post->published_at);

        // Identify inaccuracies in the PUBLISHED version first (stage 5 on the original).
        $originalCheck = empty($opts['skip_original_check'])
            ? $this->checker->check($ai, $post->title, (string) $post->body, $sources, $asOf)
            : $this->checker->check(new AiClient(maxCalls: 0), $post->title, (string) $post->body, $sources, $asOf);

        $draft = $this->rewriter->writeArticle($ai, 'revision', [
            'title' => $post->title,
            'category' => $post->category?->name ?? 'News',
            'sources' => $sources,
            'as_of' => $asOf,
            'existing' => $current,
            'known_issues' => FactChecker::numberedIssues($originalCheck)
                . (filled($opts['note'] ?? null) ? "
EDITOR NOTE: " . $opts['note'] : ''),
            'opinion' => (bool) ($opts['opinion'] ?? false),
            'allow_needs_reporting' => true,
            'update_date' => self::latestSourceDate($sources),
            'research' => $opts['research'] ?? null,
        ]);
        if (is_array($draft) && ! empty($draft['needs_reporting'])) {
            return $make('needs_research', [
                'fact_check' => $originalCheck,
                'change_log' => ['summary' => 'Needs reporting: ' . implode(' ', $draft['reporting_gaps']), 'original_issues' => $originalCheck['issues']],
            ]);
        }
        if (! $draft) {
            return $make('needs_rewrite', [
                'fact_check' => $originalCheck,
                'change_log' => ['summary' => 'The writer produced nothing usable for this article.', 'original_issues' => $originalCheck['issues']],
            ]);
        }

        [$draft, $fc] = $this->checkAndFix($ai, $draft, $sources, $asOf, $post, $opts['research'] ?? null);

        $probe = new Post(['title' => $draft['headline'], 'body' => $draft['body'], 'excerpt' => $draft['excerpt'] ?? null]);
        $probe->id = $post->id;                 // so it isn't compared with its own live version
        $gate = PublishGate::originality($probe);
        $status = match (true) {
            $fc['verdict'] === 'ready' && ! $gate => 'pending_review',
            $fc['verdict'] === 'ready' => 'needs_rewrite',
            default => $fc['verdict'],
        };

        return $make($status, [
            'story_type' => $draft['story_type'],
            'title' => $draft['headline'] ?: $post->title,
            'excerpt' => $draft['excerpt'] ?: $post->excerpt,
            'body' => $draft['body'],
            'meta_title' => $draft['meta_title'] ?: $post->meta_title,
            'meta_description' => $draft['meta_description'] ?: $post->meta_description,
            'takeaways' => \App\Support\ArticleSections::takeaways($draft['takeaways'] ?? []),
            'sources' => $this->sourceRecords($sources, $fc),
            'fact_check' => $fc + ['originality' => $gate],
            'change_log' => [
                'summary' => $draft['change_summary'],
                'corrections' => self::verifiedCorrections($draft['corrections'], $originalCheck),
                'original_issues' => $originalCheck['issues'],
            ],
            'ai_usage' => $ai->usage(),
        ]);
    }

    /**
     * Guard for edits to an already-PUBLISHED article (freshness merges): accept
     * the new body only if it passes the independent fact-check and originality.
     *
     * @param array<int,array{name:string,url:string,text:string}> $sources
     */
    public function acceptUpdate(Post $post, string $newBody, array $sources): bool
    {
        $ai = new AiClient;
        $fc = $this->checker->check($ai, $post->title, $newBody, $sources);
        $probe = clone $post;
        $probe->body = $newBody;
        $ok = $fc['verdict'] === 'ready' && ! PublishGate::originality($probe);
        Log::info("Editorial update guard #{$post->id}: " . ($ok ? 'accepted' : "rejected ({$fc['verdict']})"));

        return $ok;
    }

    /**
     * Fix passes allowed after the first fact-check (stage 7 retry limit): setting
     * max_fix_passes, default 2, capped at 6. Each pass is one writer call + one re-check.
     */
    /**
     * The writer's meta title / description, unless it claims more than the checked article: a superlative or a
     * legal conclusion the article does not state (#92, 7 Dec: "contradicting state law requiring mandatory
     * termination"). The fact-check reads the headline, excerpt and body, not the meta text.
     */
    public static function safeMeta(string $meta, array $draft, ?string $fallback): ?string
    {
        $meta = trim($meta);
        if ($meta === '') {
            return $fallback;
        }
        $reference = ($draft['headline'] ?? '') . "\n" . ($draft['excerpt'] ?? '') . "\n" . ($draft['body'] ?? '');
        $bad = array_merge(
            \App\Support\HeadlineClaimCheck::unsupportedAbsolutes($meta, strip_tags($reference)),
            \App\Support\ReportingCheck::metaProblems($meta, $reference),
        );
        if ($bad) {
            Log::warning('Writer meta text replaced: ' . implode('; ', $bad) . ' (' . $meta . ')');

            return $fallback;
        }

        return $meta;
    }

    public static function maxFixPasses(): int
    {
        return max(0, min(6, (int) Setting::get('max_fix_passes', 2)));
    }

    /**
     * Fact-check the draft; while it is not "ready" or breaks an originality rule,
     * run a targeted fix pass and check again — at most maxFixPasses() times. A pass
     * that can't be produced stops the loop. Minor findings alone never trigger a pass.
     * The best version seen is kept (a pass can make a draft worse).
     *
     * @return array{0:array,1:array} [draft, fact_check]
     */
    private function checkAndFix(AiClient $ai, array $draft, array $sources, ?string $asOf, ?Post $post = null, ?array $research = null): array
    {
        $fc = $this->checker->check($ai, $draft['headline'], $draft['body'], $sources, $asOf, false, $research, (string) ($draft['excerpt'] ?? ''), (string) ($draft['social_text'] ?? ''));
        $floor = $post ? PublishGate::minWords($draft['story_type'] ?? null, (bool) $post->is_breaking) : 0;
        $wordingOf = function (array $d) use ($post, $research): array {
            $probe = new Post(['title' => $d['headline'], 'body' => $d['body'], 'excerpt' => $d['excerpt'] ?? null]);
            $probe->forceFill(['research_package' => $research]);
            if ($post) {
                $probe->id = $post->id;
            }

            return PublishGate::originality($probe);
        };
        // The best version so far. A fix pass can make things worse (new unsupported details, or
        // the article shrinking under the word floor); then the next pass starts again from the best.
        $best = [$draft, $fc, self::draftRank($draft, $fc, $wordingOf($draft), $floor)];

        for ($pass = 1, $max = self::maxFixPasses(); $pass <= $max + 1; $pass++) {
            $wording = $wordingOf($draft);
            // A wording rule about the excerpt alone is fixed in code from the article's own checked sentences.
            if ($wording && ($swapped = self::excerptFromBody($draft, $wording, $wordingOf))) {
                $draft = $swapped;
                $wording = $wordingOf($draft);
                if (($rank = self::draftRank($draft, $fc, $wording, $floor)) <= $best[2]) {
                    $best = [$draft, $fc, $rank];
                }
            }
            // Problems code can fix from the article's own text and the research (WordingRepair; no AI).
            if ($wording && ($repaired = \App\Support\WordingRepair::apply($draft, $wordingOf, $floor, $research))) {
                $draft = $repaired;
                $wording = $wordingOf($draft);
                if (($rank = self::draftRank($draft, $fc, $wording, $floor)) <= $best[2]) {
                    $best = [$draft, $fc, $rank];
                }
            }
            // Verified with no publishing-rule problem: done. Minor findings never block, and
            // rewriting for them (often "this is supported, no error") only cost time and words.
            // Wording rules alone no longer hold a verified story (PublishGate::SOFT_RULES), so no AI pass for them.
            $blocking = PublishGate::blockingWording($wording, $fc['verdict'] === 'ready');
            if ($fc['verdict'] === 'ready' && ! $blocking) {
                break;
            }
            // Fix passes used up. A story the fact-check has passed that only breaks a publishing (wording)
            // rule gets ONE more pass: otherwise all its research and checks were spent on a story that can
            // never publish (7 Dec: #105, #106, #112 - "ready" but held for a stock phrase or a repeated lead).
            if ($pass > $max && ! ($max > 0 && $fc['verdict'] === 'ready' && $blocking)) {
                break;
            }
            // needs_research is fixable ONLY when the sole problem is claims the
            // sources don't establish as written (often a phrase or a detail): the
            // writer removes them or attributes them exactly, then it is re-checked.
            // Nothing checked, or a critical error with no fix, still holds the story.
            $unverifiedOnly = FactChecker::onlyUnverified($fc);
            $fixable = in_array($fc['verdict'], ['ready', 'needs_rewrite'], true) || $unverifiedOnly;

            // Dates no source states (e.g. "Friday, Nov. 27" when the source says Nov. 25) get one fix pass even on a "ready" draft.
            $dateFlags = empty($dateFlagsChecked) ? \App\Support\DraftCheck::unsupportedDates($draft['body'], $sources) : [];
            $dateFlagsChecked = true;
            if (! $fixable || (! $fc['issues'] && ! $wording && ! $unverifiedOnly && ! $dateFlags)) {
                break;
            }
            // Headline only (8 Dec 2026, #174): when every blocking finding is about the headline, write a new
            // headline (one short AI call, checked in code) instead of rewriting the article, which kept the headline.
            if ($fc['verdict'] !== 'ready' && ($new = $this->headlineFix($ai, $draft, $fc, $sources, $asOf, $research))) {
                [$draft, $fc] = $new;
                if (($rank = self::draftRank($draft, $fc, $wordingOf($draft), $floor)) <= $best[2]) {
                    $best = [$draft, $fc, $rank];
                }
                continue;
            }
            // Surgical first (8 Dec 2026): remove only the sentences the fact-check blocks on (never the lead,
            // never below the word floor), then at most one re-check. A whole-article AI rewrite often brought
            // new errors; it runs below only when this cannot fix the draft.
            if ($fc['verdict'] !== 'ready' && ($cut = $this->surgicalFix($ai, $draft, $fc, $sources, $asOf, $research, $floor))) {
                [$draft, $fc] = $cut;
                if (($rank = self::draftRank($draft, $fc, $wordingOf($draft), $floor)) <= $best[2]) {
                    $best = [$draft, $fc, $rank];
                }
                continue;
            }

            // Blocking style rules first — at the end of a long list of minor
            // findings they were being ignored ("news reports identified ...").
            $feedback = '';
            foreach ($wording as $msg) {
                $feedback .= "- [MUST FIX — publishing rule] {$msg} Rewrite that sentence so the problem is gone entirely.\n";
            }
            // Dates no source states: use the date the source gives for that event, or remove it.
            foreach ($dateFlags ?? [] as $date) {
                $feedback .= "- [CHECK DATE] \"{$date}\" does not appear in any source. Find the event it belongs to and use the date the source gives FOR THAT EVENT; "
                    . "if the source gives only a weekday, count it from that source's publication date with the DATE CONTEXT calendar, or write the weekday alone. Never move a date from another event in the story.\n";
            }
            $feedback .= FactChecker::feedback($fc);
            $feedback .= ($feedback !== '' ? "\n" : '') . FactChecker::unverifiedFeedback($fc);
            $fixed = $this->rewriter->writeArticle($ai, 'fix', [
                'title' => $draft['headline'],
                'sources' => $sources,
                'draft' => $draft['body'],
                'excerpt' => $draft['excerpt'] ?? '',
                'feedback' => trim($feedback),
                'research' => $research,
                // A fix must not shrink a long-enough article below the floor.
                'min_words' => $floor,
            ]);
            if (! $fixed) {
                break;
            }
            $fixed['corrections'] = $draft['corrections'];            // keep the revision's correction list
            $fixed['change_summary'] = $draft['change_summary'];      // the reader-facing summary of the revision
            $draft = $fixed;
            $fc = $this->checker->check($ai, $draft['headline'], $draft['body'], $sources, $asOf, false, $research, (string) ($draft['excerpt'] ?? ''), (string) ($draft['social_text'] ?? ''));

            $rank = self::draftRank($draft, $fc, $wordingOf($draft), $floor);
            if ($rank <= $best[2]) {
                $best = [$draft, $fc, $rank];
            } else {
                Log::info("Fact-check fix pass {$pass} made the draft worse; continuing from the best version.");
                [$draft, $fc] = $best;
            }
        }
        [$draft, $fc] = $best;
        if (($wording = $wordingOf($draft)) && ($swapped = self::excerptFromBody($draft, $wording, $wordingOf))) {
            $draft = $swapped;
        }
        // Sentences copied from a source, rewritten in our own words (local model; checked in code and re-checked).
        if ($fc['verdict'] === 'ready' && ($own = $this->ownWords($ai, $draft, $sources, $asOf, $research))) {
            [$draft, $fc] = $own;
        }

        // Fix passes used up: remove the sentences the fact-check still blocks on (if that
        // leaves a clean article), instead of holding the story.
        if ($fc['verdict'] !== 'ready' && ($trimmed = \App\Support\FlaggedClaimRemover::apply($draft, $fc, $sources, $research))) {
            [$draft, $fc] = $trimmed;
            Log::info('Fact-check: removed ' . count($fc['auto_removed']) . ' unverified sentence(s); article now ready.');
        } elseif ($fc['verdict'] !== 'ready' && ($cut = \App\Support\FlaggedClaimRemover::trim($draft, $fc, $sources, $research))) {
            // Some flagged claims could be found and removed, others not (a described claim rather
            // than the article's words). The trimmed article is accepted only if an independent
            // re-check now passes it.
            $trial = ['body' => $cut['body']] + $draft;
            $again = $this->checker->check($ai, $trial['headline'], $trial['body'], $sources, $asOf, false, $research, (string) ($trial['excerpt'] ?? ''), (string) ($trial['social_text'] ?? ''));
            if ($again['verdict'] === 'ready') {
                $again['auto_removed'] = $cut['removed'];
                $again['summary'] = trim(($again['summary'] ?? '') . ' Sentences the fact-check could not verify were removed (' . count($cut['removed']) . ').');
                [$draft, $fc] = [$trial, $again];
                Log::info('Fact-check: removed ' . count($cut['removed']) . ' flagged sentence(s); re-check passed.');
            }
        }

        return [$draft, $fc];
    }

    /**
     * Remove the flagged sentences instead of rewriting the article. Accepted only when the lead paragraph is
     * untouched and the article stays at or above the word floor. When every blocking claim is located and the
     * deterministic checks pass, no AI call is needed (FlaggedClaimRemover::apply); otherwise the sentences that
     * can be located are removed and ONE independent re-check must pass the result.
     *
     * @return array{0:array,1:array}|null [draft, fact_check], or null to fall back to an AI rewrite
     */
    /**
     * A new headline when the only blocking findings are about the headline. 8 Dec 2026, #174: "First Far-Right
     * Governor" where the sources say "first far-right state government"; three whole-article fix passes kept the
     * headline, so the story was held each time. The new headline must pass the code headline checks (absolute
     * words and figures as the sources state them, nothing the article lacks) before the one re-check.
     *
     * @return array{0:array,1:array}|null [draft, fact_check]
     */
    private function headlineFix(AiClient $ai, array $draft, array $fc, array $sources, ?string $asOf, ?array $research): ?array
    {
        if (! (bool) (int) Setting::get('headline_fix_first', '1') || ! empty($fc['unverified'])) {
            return null;
        }
        $headline = trim((string) ($draft['headline'] ?? ''));
        $critical = array_values(array_filter((array) ($fc['issues'] ?? []), fn ($i) => is_array($i) && ($i['severity'] ?? '') === 'critical'));
        $aboutHeadline = fn ($i) => trim((string) ($i['claim'] ?? '')) === $headline || str_starts_with((string) ($i['problem'] ?? ''), 'The headline');
        if ($headline === '' || ! $critical || count(array_filter($critical, $aboutHeadline)) !== count($critical)) {
            return null;
        }
        $problems = implode("\n", array_map(fn ($i) => '- ' . trim(($i['problem'] ?? '') . ' ' . ($i['fix'] ?? '')), $critical));
        $article = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</p>', "</p>\n", (string) $draft['body'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $system = "You write one news headline for the article below. The current headline was rejected for the problems listed.\n"
            . "Write a new headline, roughly 50-75 characters, that states only what the article states, using the sources' own wording "
            . "for any first/only/largest-type word and any figure, or leaving them out. No clickbait. " . HeadlineGuard::TERM_RULE;
        $user = "CURRENT HEADLINE: {$headline}\n\nPROBLEMS:\n{$problems}\n\nARTICLE:\n" . \Illuminate\Support\Str::limit($article, 6000, '');
        try {
            $data = $ai->json('headline_fix', $system, $user, ['headline' => ['type' => 'string']], \App\Support\AiModels::writer(), 90);
        } catch (\Throwable) {
            return null;
        }
        $new = trim(trim(strip_tags((string) ($data['headline'] ?? ''))), " \"'");
        $reference = $article . ' ' . ($draft['excerpt'] ?? '');
        if ($new === '' || $new === $headline || mb_strlen($new) > 110
            || \App\Support\HeadlineClaimCheck::findings($new, (string) $draft['body'], $sources) !== []
            || ! HeadlineGuard::safe($new, $reference, 110)) {
            Log::info("Headline fix rejected: \"{$new}\" (was \"{$headline}\")");

            return null;
        }
        $trial = ['headline' => $new] + $draft;
        $again = $this->checker->check($ai, $trial['headline'], $trial['body'], $sources, $asOf, false, $research, (string) ($trial['excerpt'] ?? ''), (string) ($trial['social_text'] ?? ''));
        Log::info("Headline fix: \"{$headline}\" -> \"{$new}\" (re-check: {$again['verdict']})");

        return $again['verdict'] === 'ready' || (int) ($again['critical'] ?? 99) < count($critical) ? [$trial, $again] : null;
    }

    /**
     * Own words (16 Dec 2026). The writer is told to write originally, but drafts still repeated a source's sentences
     * (median 12 per article; ChatGPT rated one 4.5/10 for originality). Code finds the sentences that share a run of
     * 8+ words with a source (quotations aside); the local model rewrites only those, keeping every fact. Each rewrite
     * must add no number, name or quotation (SourceEditor::styleProblem), the article must copy less than before,
     * and the fact-check must still pass, or the draft stays as it was. Setting own_words_pass (default on);
     * own_words_min copied sentences before it runs (default 3). Returns [draft, fact_check] or null.
     */
    private function ownWords(AiClient $ai, array $draft, array $sources, ?string $asOf, ?array $research): ?array
    {
        if (! (bool) (int) Setting::get('own_words_pass', '1')) {
            return null;
        }
        $body = (string) ($draft['body'] ?? '');
        $copied = SourceEditor::copiedSentences($body, $sources, 100);
        // Only sentences that are plain text in the HTML: one with a link inside is left as it is (never lose a link).
        $copied = array_values(array_filter($copied, fn ($s) => substr_count($body, $s) === 1));
        if (count($copied) < max(1, (int) Setting::get('own_words_min', 3))) {
            return null;
        }
        $batch = array_slice($copied, 0, 10);
        $system = "You are a news editor. Each numbered sentence below is from our article and repeats a source's wording too closely.\n"
            . "Rewrite every sentence in fresh words and a different sentence structure, the way a reporter writing their own story would.\n"
            . "Keep every fact exactly: names, numbers, dates, places, who said it, and the same certainty (could, may, expected, "
            . "forecasters say). Add nothing and remove nothing. Text inside quotation marks stays word for word. "
            . 'Return one rewrite per sentence, with its number.';
        $user = "SENTENCES:\n" . implode("\n", array_map(fn ($s, $i) => ($i + 1) . '. ' . $s, $batch, array_keys($batch)));
        $item = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer'], 'text' => ['type' => 'string']], 'required' => ['n', 'text'], 'additionalProperties' => false];
        try {
            $data = $ai->json('own_words', $system, $user, ['rewrites' => ['type' => 'array', 'items' => $item]], \App\Support\AiModels::writer(), 150);
        } catch (\Throwable) {
            return null;
        }
        $edits = self::ownWordsEdits($batch, (array) ($data['rewrites'] ?? []));
        if (! $edits) {
            return null;
        }
        try {
            $trial = SourceEditor::apply($draft, $edits, $sources, $dropped);
        } catch (\Throwable) {
            return null;
        }
        $left = count(array_filter(SourceEditor::copiedSentences((string) $trial['body'], $sources, 100), fn ($s) => substr_count((string) $trial['body'], $s) === 1));
        if ($trial['body'] === $draft['body'] || $left >= count($copied)) {
            return null;
        }
        $again = $this->checker->check($ai, $trial['headline'], $trial['body'], $sources, $asOf, false, $research, (string) ($trial['excerpt'] ?? ''), (string) ($trial['social_text'] ?? ''));
        Log::info('Own words: ' . (count($edits) - count($dropped)) . ' of ' . count($copied) . " copied sentence(s) rewritten, {$left} left (re-check: {$again['verdict']}).");

        return $again['verdict'] === 'ready' ? [$trial, $again] : null;
    }

    /** Has OpenAI already reviewed this story (a review it actually answered, not a skip)? One paid review per story. */
    public static function alreadyReviewed(Post $post): bool
    {
        return $post->exists && \App\Models\EditorReview::where('post_id', $post->id)->where('outcome', '!=', 'skipped')->exists();
    }

    /** The model's numbered rewrites as body style edits (an unchanged or empty rewrite is skipped). */
    public static function ownWordsEdits(array $sentences, array $rewrites): array
    {
        $edits = [];
        foreach ($rewrites as $r) {
            $i = (int) ($r['n'] ?? 0) - 1;
            $text = trim((string) ($r['text'] ?? ''));
            if (isset($sentences[$i]) && $text !== '' && $text !== $sentences[$i] && ! isset($edits[$i])) {
                $edits[$i] = ['type' => 'style', 'field' => 'body', 'original' => $sentences[$i], 'replacement' => $text, 'reason' => 'own words'];
            }
        }

        return array_values($edits);
    }

    private function surgicalFix(AiClient $ai, array $draft, array $fc, array $sources, ?string $asOf, ?array $research, int $floor): ?array
    {
        if (! (bool) (int) Setting::get('surgical_fix_first', '1')) {
            return null;
        }
        $lead = fn (string $body) => preg_match('#<p\b[^>]*>(.*?)</p>#is', $body, $m) ? trim(preg_replace('/\s+/', ' ', $m[1])) : '';
        $original = $lead((string) ($draft['body'] ?? ''));
        $acceptable = fn (string $body) => $original !== '' && $lead($body) === $original && str_word_count(strip_tags($body)) >= $floor;

        if (($all = \App\Support\FlaggedClaimRemover::apply($draft, $fc, $sources, $research)) && $acceptable((string) $all[0]['body'])) {
            Log::info('Surgical fix: removed ' . count($all[1]['auto_removed'] ?? []) . ' flagged sentence(s); no rewrite needed.');

            return $all;
        }
        $cut = \App\Support\FlaggedClaimRemover::trim($draft, $fc, $sources, $research);
        if (! $cut || ! $acceptable($cut['body'])) {
            return null;
        }
        $trial = ['body' => $cut['body']] + $draft;
        $again = $this->checker->check($ai, $trial['headline'], $trial['body'], $sources, $asOf, false, $research, (string) ($trial['excerpt'] ?? ''), (string) ($trial['social_text'] ?? ''));
        if ($again['verdict'] !== 'ready') {
            return null;
        }
        $again['auto_removed'] = $cut['removed'];
        $again['summary'] = trim(($again['summary'] ?? '') . ' Flagged sentences were removed (' . count($cut['removed']) . ') and the article was checked again.');
        Log::info('Surgical fix: removed ' . count($cut['removed']) . ' flagged sentence(s); re-check passed.');

        return [$trial, $again];
    }

    /**
     * Lower is better: ready before needs_rewrite before needs_research, then fewer critical
     * findings, fewer unverified claims, fewer publishing-rule problems, at or above the word
     * floor, and fewer minor findings. Compared as arrays (element by element).
     *
     * @return array<int,int>
     */
    public static function draftRank(array $draft, array $fc, array $wording, int $floor): array
    {
        $verdict = ['ready' => 0, 'needs_rewrite' => 1][$fc['verdict'] ?? ''] ?? 2;
        $critical = count(array_filter((array) ($fc['issues'] ?? []), fn ($i) => ($i['severity'] ?? '') === 'critical'));

        return [
            $verdict,
            $critical,
            count((array) ($fc['unverified'] ?? [])),
            count($wording),
            str_word_count(strip_tags((string) ($draft['body'] ?? ''))) < $floor ? 1 : 0,
            count((array) ($fc['issues'] ?? [])) - $critical,
        ];
    }

    /**
     * When the only publishing-rule problems are about the excerpt (it repeats the lead or the
     * headline), use a sentence from later in the article instead: those sentences have been
     * fact-checked, and the excerpt itself is not. The writer used to get only the body in a
     * fix pass, so a "ready" story stayed blocked by its excerpt until it went stale.
     */
    public static function excerptFromBody(array $draft, array $wording, callable $wordingOf): ?array
    {
        $excerptRules = ['excerpt-repeats-lead', 'excerpt-restates-headline', 'excerpt-fragment'];
        $before = array_keys($wording);
        if (! array_intersect($before, $excerptRules)) {
            return null;
        }
        preg_match_all('#<p\b[^>]*>(.*?)</p>#is', (string) ($draft['body'] ?? ''), $m);
        foreach (array_slice($m[1], 1) as $para) {
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($para), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            foreach (\App\Support\EditorialStandards::sentences($text) as $sentence) {
                $words = str_word_count($sentence);
                // A whole statement of fact: no quotation (out of context it can mislead), no dangling "He"/"It".
                if ($words < 12 || mb_strlen($sentence) > 280 || preg_match('/["\x{201C}\x{201D}]/u', $sentence)
                    || \App\Support\EditorialStandards::isFragment($sentence) || \App\Support\EditorialStandards::excerptNeedsContext($sentence)
                    || preg_match('/^(He|She|It|They|This|That|These|Those|His|Her|Its|Their|But|And|Also|However)\b/', $sentence)) {
                    continue;
                }
                $try = ['excerpt' => $sentence] + $draft;
                $after = array_keys($wordingOf($try));
                if (! array_intersect($after, $excerptRules) && ! array_diff($after, $before)) {
                    return $try;
                }
            }
        }

        return null;
    }

    /**
     * PROPOSED corrections for the editor (never published without an editor
     * confirming each one — see PostRevision::apply). Filtered in code: keep only
     * those the writer tied to a CRITICAL finding on the published version where
     * the sources establish the right fact. A removed unsupported detail,
     * rewording or added attribution is an edit, not a correction.
     *
     * @param array<int,array{issue:int,text:string}> $claimed
     * @return array<int,string>
     */
    public static function verifiedCorrections(array $claimed, array $originalCheck): array
    {
        $allowed = array_flip(FactChecker::correctableIssues($originalCheck));
        $out = [];
        $seen = [];
        foreach ($claimed as $c) {
            $n = (int) ($c['issue'] ?? 0);
            $text = (string) ($c['text'] ?? '');
            // "The sources do not support X" means X was removed, not that X was wrong.
            $isRemoval = (bool) preg_match('/\b(do(es)? not support|not supported|unsupported|could not be (verified|confirmed)|no (provided )?source)\b/i', $text);
            // The same correction cited against several findings is one correction.
            $key = mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)));
            if (isset($allowed[$n]) && ! $isRemoval && ! isset($out[$n]) && ! isset($seen[$key])) {
                $out[$n] = $text;
                $seen[$key] = true;
            }
        }

        return array_values($out);
    }

    /**
     * The story's own source (re-fetched) plus independent coverage, ranked by
     * source preference, as [{name,url,title,published_at,accessed_at,tier,text}].
     */
    /** Add one run's AI usage to an article's running total (calls, tokens, cost, by stage, by model). */
    /** Gate failures a writer pass cannot fix: not fact-checked, unverified claims, too few sources, too old. */
    public const RESCUE_BLOCKERS = ['not-verified', 'unverified-claims', 'single-source', 'stale'];

    /** May a held story with these publish-gate failures be rescued (wording, structure or length only)? */
    public static function rescuable(array $fails): bool
    {
        return $fails !== [] && ! array_intersect(array_keys($fails), self::RESCUE_BLOCKERS)
            && ! array_filter(array_keys($fails), fn ($k) => str_starts_with((string) $k, 'faq-'));
    }

    /** The post as it would be with this draft's headline, excerpt and body (for the publish rules; never saved). */
    public static function draftProbe(Post $post, array $d): Post
    {
        $probe = clone $post;
        $probe->title = filled($d['headline'] ?? null) ? $d['headline'] : $post->title;
        $probe->excerpt = $d['excerpt'] ?? $post->excerpt;
        $probe->body = $d['body'];

        return $probe;
    }

    /**
     * Code repairs (no AI) for a fact-checked "ready" story the publish gate holds for wording: the excerpt from a
     * checked sentence, full names, named sources, a weak last paragraph dropped (WordingRepair). Saves and returns
     * true when something was repaired. posts:promote-queued runs it before the gate.
     */
    public static function repairHeld(Post $post): bool
    {
        if ($post->review_status !== 'ready') {
            return false;
        }
        $draft = ['headline' => (string) $post->title, 'excerpt' => (string) $post->excerpt, 'body' => (string) $post->body];
        $wordingOf = fn (array $d) => PublishGate::originality(self::draftProbe($post, $d));
        $wording = $wordingOf($draft);
        if (! $wording) {
            return false;
        }
        $research = is_array($post->research_package) ? $post->research_package : null;
        $out = self::excerptFromBody($draft, $wording, $wordingOf) ?? $draft;
        $floor = PublishGate::toleratedWords(PublishGate::minWords($post->story_type, (bool) $post->is_breaking));
        $out = \App\Support\WordingRepair::apply($out, $wordingOf, $floor, $research) ?? $out;
        if ($out['body'] === $draft['body'] && $out['excerpt'] === $draft['excerpt']) {
            return false;
        }
        $fixed = array_keys(array_diff_key($wording, $wordingOf($out)));
        $post->forceFill(['excerpt' => $out['excerpt'], 'body' => $out['body']])->saveQuietly();
        \App\Support\EditorialLog::write("Repaired #{$post->id} in code (no AI): " . implode(', ', $fixed) . '.');

        return true;
    }

    /**
     * ONE rescue round for a fact-checked "ready" story the publish gate holds only for wording, structure or length
     * (7 Dec: #105, #106, #112, #114, #115 and #116 were researched, written and checked - ~5 AI calls each - then held
     * for good). Code repairs first; then one writer fix pass with the gate's findings and one fact-check. The new
     * version replaces the old only if it is "ready" and passes the whole publish gate. Once per story
     * (research_package.rescue). Returns null when the story now passes, else why not.
     */
    public function rescue(Post $post): ?string
    {
        $min = $post->is_breaking ? BreakingPublisher::minSources() : null;   // the same rule posts:promote-queued uses
        $fails = PublishGate::failures($post, $min);
        if (! empty($post->research_package['rescue'])) {
            return 'rescue round already used';
        }
        // Marked first, whatever happens next: a story is never picked for a rescue twice.
        $package = (array) $post->research_package;
        $package['rescue'] = ['at' => now()->toIso8601String(), 'held_for' => array_keys($fails)];
        $post->forceFill(['research_package' => $package])->saveQuietly();
        if ($post->review_status !== 'ready' || ! self::rescuable($fails)) {
            return 'not a rescue candidate';
        }

        if (self::repairHeld($post) && ! PublishGate::failures($post->refresh(), $min)) {
            return null;   // code repairs were enough
        }
        $fails = PublishGate::failures($post, $min);
        if (! self::rescuable($fails)) {
            return 'rescue: ' . implode(', ', array_keys($fails)) . ' cannot be fixed by a rewrite';
        }
        $sources = $this->recordedSources($post);
        if (! $sources) {
            return 'rescue: no readable source text recorded on the story';
        }

        $research = ! empty($package['event']) ? $package : null;
        $floor = PublishGate::minWords($post->story_type, (bool) $post->is_breaking);
        $words = str_word_count(strip_tags((string) $post->body));
        $feedback = '';
        foreach ($fails as $key => $msg) {
            $feedback .= $key === 'thin'
                ? "- [MUST FIX — length] The article is {$words} words; it must be at least {$floor}. Develop it using ONLY material the "
                    . 'sources and research above state: further verified details, official statements with exact attribution, the sequence of '
                    . "events, background the sources establish. Never pad, repeat a point, speculate or add anything they do not state.\n"
                : "- [MUST FIX — publishing rule] {$msg} Rewrite that part so the problem is gone entirely.\n";
        }

        $ai = new AiClient;
        $fixed = $this->rewriter->writeArticle($ai, 'fix', [
            'title' => (string) $post->title,
            'sources' => $sources,
            'draft' => (string) $post->body,
            'excerpt' => (string) $post->excerpt,
            'feedback' => trim($feedback) . "\nKeep every accurate fact, attribution and link already in the draft.",
            'research' => $research,
            'min_words' => $floor,
        ]);
        $keepUsage = fn () => $post->forceFill(['ai_usage' => self::addUsage($post->ai_usage, $ai->usage())])->saveQuietly();
        if (! $fixed) {
            $keepUsage();
            \App\Support\EditorialLog::write("Rescue #{$post->id}: the writer produced nothing usable" . (Rewriter::$lastReject ? ' (' . Rewriter::$lastReject . ')' : '') . '; story stays held.');

            return 'rescue: the writer produced nothing usable';
        }
        $wordingOf = fn (array $d) => PublishGate::originality(self::draftProbe($post, $d));
        $fixed = \App\Support\WordingRepair::apply($fixed, $wordingOf, $floor, $research) ?? $fixed;
        $fc = $this->checker->check($ai, (string) $fixed['headline'], (string) $fixed['body'], $sources, null, false, $research, (string) ($fixed['excerpt'] ?? ''));

        $probe = self::draftProbe($post, $fixed);
        $probe->fact_check = $fc;
        $probe->review_status = $fc['verdict'];
        $left = PublishGate::failures($probe, $min);
        if ($fc['verdict'] !== 'ready' || $left) {
            $keepUsage();
            $why = $fc['verdict'] !== 'ready' ? "the rewrite did not pass the fact-check ({$fc['verdict']})" : 'still held for ' . implode(', ', array_keys($left));
            \App\Support\EditorialLog::write("Rescue #{$post->id}: {$why}; the earlier version stays (held).");

            return "rescue: {$why}";
        }

        $post->forceFill([
            'title' => $probe->title,
            'excerpt' => $probe->excerpt,
            'body' => $probe->body,
            'faqs' => \App\Support\EditorialStandards::checkedFaqs($post->faqs, (string) $probe->body),
            'sources' => $this->sourceRecords($sources, $fc),
            'fact_check' => $fc,
            'review_status' => 'ready',
            'ai_usage' => self::addUsage($post->ai_usage, $ai->usage()),
        ])->save();
        $card = PublishGate::scorecard($post->refresh());
        $post->forceFill(['fact_check' => ['scorecard' => $card] + (array) $post->fact_check])->saveQuietly();
        \App\Support\EditorialLog::write("Rescue #{$post->id}: rewritten for " . implode(', ', array_keys($fails)) . ' — fact-check ready, publish gate pass.');

        return null;
    }

    public static function addUsage(?array $total, array $run): array
    {
        $t = (array) ($total ?? []);
        foreach (['calls', 'prompt_tokens', 'completion_tokens', 'brave_requests'] as $k) {
            $t[$k] = (int) ($t[$k] ?? 0) + (int) ($run[$k] ?? 0);
        }
        $t['estimated_usd'] = round((float) ($t['estimated_usd'] ?? 0) + (float) ($run['estimated_usd'] ?? 0), 4);
        foreach (['by_stage', 'by_model'] as $group) {
            foreach ((array) ($run[$group] ?? []) as $name => $row) {
                $old = (array) ($t[$group][$name] ?? []);
                foreach ($row as $k => $v) {
                    $old[$k] = is_numeric($v) ? round((float) ($old[$k] ?? 0) + (float) $v, 5) : $v;
                }
                $t[$group][$name] = $old;
            }
        }

        return $t;
    }

    /** Cache key that limits the expand pass to once per story (shared with the breaking lane). */
    public static function expandFlag(Post $post): string
    {
        return "expand-pass:{$post->id}";
    }

    /**
     * The research package for these packets: reused when the same sources were
     * analysed recently (2h; 45 min for a developing story, so updates aren't
     * hidden), otherwise a fresh research-model call.
     */
    private function researchPackage(AiClient $ai, Post $post, array $packets, ?string &$why = null): ?array
    {
        $old = (array) ($post->research_package ?? []);
        $fresh = ! empty($old['event']['ongoing']) ? 45 : 120;
        if (($old['source_hash'] ?? null) === ResearchAnalyst::sourceHash($packets) && empty($old['error'])
            && filled($old['researched_at'] ?? null) && \Illuminate\Support\Carbon::parse($old['researched_at'])->gte(now()->subMinutes($fresh))) {
            return $old;
        }

        return app(ResearchAnalyst::class)->analyze($ai, $post, $packets, $why);
    }

    /**
     * Keep the story as a draft and record why (research failure, hold, reject).
     * "needs_research" holds are retried later (StorySynthesizer::retryDue, max 3);
     * "rejected" stories leave the queue. Nothing is ever published from here.
     */
    private function holdForResearch(Post $post, AiClient $ai, int $braveBefore, string $reason, ?string $status = 'needs_research'): string
    {
        $package = (array) ($post->research_package ?? []);
        if ($status !== null && empty($package['researched_at'])) {
            $package = ['error' => $reason, 'at' => now()->toIso8601String()];
        }
        $package['hold_reason'] = $reason;

        $attrs = [
            'research_package' => $package,
            'ai_usage' => $ai->usage() + ['brave_requests' => WebResearcher::$requests - $braveBefore],
        ];
        if ($status !== null) {
            $attrs['review_status'] = $status;
            $attrs['web_researched_at'] = now();
        }
        if ($status === 'rejected') {
            $attrs['queued_at'] = null;   // out of the queue for good
        }
        $post->forceFill($attrs)->save();
        \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: held ({$status}) — {$reason}");

        return $status === 'rejected' ? "rejected: {$reason}" : "held: {$reason}";
    }

    /**
     * Event identity, not headline similarity: another live or ready post already covers
     * this event and its latest development (SameEvent: same key, or same dates and
     * the same event in other words). A genuinely newer development may be an update.
     */
    private function sameEventAlreadyCovered(Post $post, array $package): ?string
    {
        return \App\Support\SameEvent::covering($post, $package)['reason'] ?? null;
    }

    /**
     * ONE expand pass for a fact-checked draft that is only too short (the
     * breaking fast lane calls it once per story). The writer develops the article
     * using ONLY the sources already recorded on it — no new research — then it is
     * fact-checked again. The longer version replaces the verified one only if it
     * is "ready" AND reaches $minWords; otherwise the verified version is kept.
     * Returns null when the post was updated, or why it wasn't.
     */
    public function expandToLength(Post $post, int $minWords): ?string
    {
        $sources = $this->recordedSources($post);
        if (! $sources) {
            return 'expand pass: no readable source text recorded on the story';
        }

        $ai = new AiClient;
        $words = str_word_count(strip_tags((string) $post->body));
        $draft = $this->rewriter->writeArticle($ai, 'fix', [
            'title' => $post->title,
            'sources' => $sources,
            'draft' => (string) $post->body,
            'research' => ! empty($post->research_package['event']) ? $post->research_package : null,
            'feedback' => "- [MUST FIX — length] The article is {$words} words; it must be at least {$minWords}. Develop it using ONLY "
                . 'material stated in the research above: further verified details, official statements and their exact '
                . 'attribution, the sequence of events, and background the sources establish. Never pad, repeat a point, '
                . 'speculate, generalize, or add anything the research does not state. Keep every accurate fact, attribution '
                . 'and link already in the draft. Do not add a summary, takeaways, Sources list or closing commentary.',
        ]);
        if (! $draft) {
            return 'expand pass: the writer produced nothing usable';
        }
        $draft += ['corrections' => [], 'change_summary' => ''];

        [$draft, $fc] = $this->checkAndFix($ai, $draft, $sources, null, $post, ! empty($post->research_package['event']) ? $post->research_package : null);
        $newWords = str_word_count(strip_tags((string) $draft['body']));
        if ($fc['verdict'] !== 'ready') {
            $post->forceFill(['ai_usage' => self::addUsage($post->ai_usage, $ai->usage())])->saveQuietly();

            return "expand pass: the longer draft did not pass the fact-check ({$fc['verdict']}); kept the verified version";
        }
        if ($newWords < $minWords) {
            $post->forceFill(['ai_usage' => self::addUsage($post->ai_usage, $ai->usage())])->saveQuietly();

            return "expand pass: still {$newWords} words (needs {$minWords}); kept the verified version";
        }

        $post->forceFill([
            'body' => $draft['body'],
            'fact_check' => $fc,
            'review_status' => 'ready',
            'sources' => $this->sourceRecords($sources, $fc),
            'ai_usage' => self::addUsage($post->ai_usage, $ai->usage()),   // the article's total, not just this pass
        ])->save();
        \App\Support\EditorialLog::write("Editorial pipeline #{$post->id}: expanded {$words} → {$newWords} words, fact-check ready");

        return null;
    }

    /** Readable text of the sources already recorded on a post (no new research). */
    private function recordedSources(Post $post): array
    {
        $out = [];
        $urls = array_filter(array_merge([$post->source_url], array_map(fn ($s) => is_array($s) ? ($s['url'] ?? null) : null, (array) $post->sources)));
        foreach (array_unique($urls) as $url) {
            $page = $this->fetcher->extract($url);
            $text = (string) ($page['text'] ?? '');
            if (str_word_count($text) >= 120) {
                $out[] = ['text' => $text] + $this->researcher->sourceRecord($url, $page);
            }
        }

        return array_slice($out, 0, 5);
    }

    /** Is $candidate the same report as $source, published earlier (the original that $source republished)? */
    public static function isOriginalOf(array $candidate, array $source): bool
    {
        $a = $candidate['published_at'] ?? null;
        $b = $source['published_at'] ?? null;
        if (! $a || ! $b || ! WebResearcher::isCopyOf((string) ($candidate['title'] ?? ''), (string) ($candidate['text'] ?? ''), [$source])) {
            return false;
        }
        try {
            return \Illuminate\Support\Carbon::parse($a)->lt(\Illuminate\Support\Carbon::parse($b));
        } catch (\Throwable) {
            return false;
        }
    }

    public function gatherSources(Post $post, int $max): array
    {
        $out = [];
        $seen = [];
        $add = function (string $url, ?string $fallbackText = null) use (&$out, &$seen) {
            $host = Str::lower(preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST)));
            if ($host === '' || isset($seen[$host])) {
                return;
            }
            if ($this->researcher->blockedHost($host)) {
                return;   // blogs / platforms never count as sources
            }
            $page = $this->fetcher->extract($url);
            $text = (string) ($page['text'] ?? '') ?: (string) $fallbackText;
            if (str_word_count($text) < 120 || WebResearcher::isCopyOf((string) ($page['title'] ?? ''), $text, $out)) {
                return;   // too thin, or a republished copy of a source we already have
            }
            $seen[$host] = true;
            $out[] = ['text' => $text] + $this->researcher->sourceRecord($url, $page);
        };

        // The originating report first (fall back to our draft's own text if the page is gone).
        if (filled($post->source_url)) {
            $add($post->source_url, $post->status === 'draft' && ! \App\Support\EditorSettings::enabled() ? strip_tags((string) $post->body) : null);
        }
        // Sources already recorded on the post.
        foreach ((array) $post->sources as $s) {
            if (count($out) >= $max) {
                break;
            }
            if (is_array($s) && filled($s['url'] ?? null)) {
                $add($s['url']);
            }
        }
        // Independent coverage from the open web.
        if (count($out) < $max && $this->researcher->enabled()) {
            foreach ($this->researcher->research($post->title, array_keys($seen), $max - count($out) + 2, (string) ($out[0]['text'] ?? '')) as $r) {
                if (count($out) >= $max) {
                    break;
                }
                $host = Str::lower(preg_replace('/^www\./', '', (string) parse_url($r['url'], PHP_URL_HOST)));
                if (! isset($seen[$host]) && $out && self::isOriginalOf($r, $out[0])) {
                    // The report our feed item republished (16 Dec: New York Post copying FOX Weather): credit the original.
                    $seen[$host] = true;
                    $out[0] = $r;

                    continue;
                }
                if (! isset($seen[$host]) && ! WebResearcher::isCopyOf((string) ($r['title'] ?? ''), (string) $r['text'], $out)) {
                    $seen[$host] = true;
                    $out[] = $r;
                }
            }
        }

        // Preferred sources first, but keep the originating report at the top.
        $first = array_shift($out);
        usort($out, fn ($a, $b) => ($a['tier'] ?? 2) <=> ($b['tier'] ?? 2));

        // One shrink for writer, fix passes and fact-checker: they all judge the same excerpts.
        return SourcePacket::prepare(array_values(array_filter(array_merge([$first], $out))), $post->title);
    }

    /**
     * Evidence for checking an edit to a published article: the pages of the
     * sources already on record (re-fetched, cached) plus any new ones.
     *
     * @param array<int,array{name:string,url:string,text:string}> $extra
     */
    public function recordedEvidence(Post $post, array $extra = []): array
    {
        $out = [];
        $urls = array_filter(array_merge([$post->source_url], array_map(fn ($s) => is_array($s) ? ($s['url'] ?? null) : null, (array) $post->sources)));
        foreach (array_unique($urls) as $url) {
            $page = $this->fetcher->extract($url);
            if (str_word_count((string) ($page['text'] ?? '')) >= 120) {
                $out[] = ['text' => $page['text']] + $this->researcher->sourceRecord($url, $page);
            }
        }

        return SourcePacket::prepare(array_merge($out, $extra), $post->title);
    }

    /**
     * Flag sources published or last updated AFTER our article went out: facts
     * found only in them are later developments (Update paragraph only). This is
     * data, not a prompt hope — the writer and fact-checker both see the label.
     */
    public static function markLaterSources(array $sources, $publishedAt): array
    {
        if (! $publishedAt) {
            return $sources;
        }
        $pub = \Illuminate\Support\Carbon::parse($publishedAt);
        foreach ($sources as $i => $s) {
            $later = false;
            foreach (['published_at', 'modified_at'] as $f) {
                try {
                    $later = $later || (filled($s[$f] ?? null) && \Illuminate\Support\Carbon::parse($s[$f])->gt($pub));
                } catch (\Throwable) {
                }
            }
            $sources[$i]['later'] = $later;
        }

        return $sources;
    }

    /** Date for an "Update" label: the latest publish/update time among later sources (NY time). */
    public static function latestSourceDate(array $sources): ?string
    {
        $latest = null;
        foreach ($sources as $s) {
            if (empty($s['later'])) {
                continue;
            }
            foreach (['published_at', 'modified_at'] as $f) {
                try {
                    $d = filled($s[$f] ?? null) ? \Illuminate\Support\Carbon::parse($s[$f]) : null;
                } catch (\Throwable) {
                    $d = null;
                }
                if ($d && (! $latest || $d->gt($latest))) {
                    $latest = $d;
                }
            }
        }

        return $latest?->setTimezone(config('app.display_timezone', 'America/New_York'))->format('F j, Y');
    }

    /** Source records for storage: no article text, plus the claims each supports. */
    private function sourceRecords(array $sources, array $fc): array
    {
        return array_values(array_map(function ($s) use ($fc) {
            $rec = array_diff_key($s, ['text' => true]);
            $rec['supports'] = $fc['source_support'][$s['url']] ?? [];

            return $rec;
        }, $sources));
    }
}
