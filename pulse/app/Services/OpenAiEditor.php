<?php

namespace App\Services;

use App\Models\EditorReview;
use App\Models\Post;
use App\Support\EditorBudget;
use App\Support\EditorPriority;
use App\Support\EditorSettings;
use App\Support\VerificationProfile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * The OpenAI editor's review of one locally approved draft. Ollama stays the writer and the publisher; this is
 * an optional senior editor. Two strategies (OpenAI Editor settings):
 *  - cascade (default): gpt-5.4-mini reviews every article; gpt-5.4 gives a second opinion only where mini is
 *    unsure, and only with budget beyond what mini needs for the rest of the month (secondOpinion()).
 *  - single: one model for everything, as below.
 *
 *   1. review the draft against its sources → approved | corrected | needs_research | hold
 *   2. needs_research → Laravel runs up to 2 SearXNG searches (EditorResearch) and fetches readable passages
 *   3. one final review with the new passages → approved | corrected | hold
 * At most 2 OpenAI calls per article attempt; no loops. Every call is reserved against the monthly budget
 * first (EditorBudget) and settled after.
 *
 * Outcomes for the pipeline:
 *   approved / corrected  → final draft goes to publication gates
 *   held                  → manual review
 *   sent_back             → historical database label for unresolved concerns. Keep independent edits.
 *                           Explicit disputes go to a human, never to a local rewrite.
 *   skipped               → OpenAI could not review before raising any concern (off for this article, no key,
 *                           budget, cooldown, outage...): the local result stands, or a hold if the fallback
 *                           setting says so
 */
final class OpenAiEditor
{
    public const COOLDOWN_KEY = 'openai-editor-cooldown';

    /** Reason codes shown in the monitor. */
    public const REASONS = [
        'approved' => 'Approved without changes',
        'corrected' => 'Successfully corrected',
        'editor_hold' => 'Held: unsupported or conflicting evidence',
        'insufficient_evidence' => 'Insufficient evidence',
        'conflicting_evidence' => 'Conflicting evidence',
        'invalid_corrections' => 'Invalid corrections',
        'research_unavailable' => 'Research unavailable (SearXNG)',
        'research_disabled' => 'Research switched off',
        'budget_exhausted' => 'Monthly budget exhausted',
        'second_opinion_budget' => 'No second opinion (budget kept for the month)',
        'openai_unavailable' => 'OpenAI unavailable',
        'invalid_output' => 'Unusable reply',
        'cooldown' => 'Paused after an OpenAI failure',
        'no_key' => 'No API key',
        'not_priority' => 'Not a priority article (budget saving)',
        'no_evidence' => 'No readable source text',
        'too_large' => 'Draft and sources too large',
        'unpriced_model' => 'Model price unknown',
    ];

    private array $rec = [];

    private float $started = 0;

    private bool $mandatoryVerification = false;

    private array $preflightSources = [];

    public function __construct(private EditorResearch $research) {}

    /**
     * @param  bool  $save  false for previews: nothing is stored on the post (the ledger still records real spend)
     * @return array{outcome:string, draft:array, reason_code:?string, reason:?string, concerns:array, added_sources:array, report:array}
     */
    public function review(AiClient $ai, ?Post $post, array $draft, array $sources, array $fc = [], bool $save = true): array
    {
        $this->started = microtime(true);
        $this->mandatoryVerification = VerificationProfile::mandatory($draft);
        $this->preflightSources = [];
        $model = EditorSettings::model();
        $this->rec = ['post_id' => $post?->id, 'model' => $model, 'calls' => 0, 'searches' => 0, 'prompt_tokens' => 0,
            'completion_tokens' => 0, 'usd' => 0.0, 'original' => Arr::only($draft, SourceEditor::FIELDS), 'edits' => [],
            'dropped' => [], 'concerns' => [], 'search_requests' => [], 'sources' => [], 'second_opinion' => null];

        if (blank(EditorSettings::key())) {
            return $this->finishSkip($draft, 'no_key', 'no OpenAI editor key configured', $save);
        }
        if ($until = Cache::get(self::COOLDOWN_KEY)) {
            return $this->finishSkip($draft, 'cooldown', 'paused after an OpenAI failure until ' . ($until['until'] ?? '?') . ': ' . ($until['why'] ?? ''), $save);
        }
        $reasons = EditorPriority::reasons($post, $draft, $fc);
        $this->rec['priority'] = EditorPriority::isPriority($reasons);
        $this->rec['priority_reasons'] = $reasons;
        $mode = EditorSettings::priorityMode();
        if (! $this->rec['priority'] &&($mode === 'priority' || ($mode === 'auto' && EditorPriority::budgetShort()))) {
            return $this->finishSkip($draft, 'not_priority', $mode === 'priority' ? 'priority articles only' : 'budget saved for priority articles this month', $save);
        }

        $evidence = array_values(array_filter($sources, fn ($s) => trim((string) ($s['text'] ?? '')) !== ''));
        $evidence = array_map(fn ($s) => Arr::only($s, ['url', 'name', 'title', 'published_at', 'modified_at', 'text']), $evidence);
        if (! $evidence) {
            return $this->finishSkip($draft, 'no_evidence', 'no readable source passages', $save);
        }
        // The 3 most-copied sentences only: each rewrite is paid output.
        $copied = EditorSettings::improvements() ? SourceEditor::copiedSentences((string) ($draft['body'] ?? ''), $evidence, 3) : [];
        // Regulatory implementation is a material claim: get official evidence before the first paid call.
        // The preflight consumes one of the existing search slots, not another API call.
        if ($this->mandatoryVerification) {
            if (EditorSettings::maxCalls() < 2) {
                return $this->finish('held', $draft, 'insufficient_evidence', 'Regulatory verification requires two review passes', $save);
            }
            if (EditorSettings::researchEnabled() && EditorSettings::maxSearches() > 0) {
                $found = $this->research->run([VerificationProfile::request($draft)], $evidence, 1);
                $this->rec['searches'] = $found['searches'];
                $this->rec['search_requests'] = $found['log'];
                $this->preflightSources = $found['sources'];
                $evidence = array_merge($evidence, $this->preflightSources);
            }
            if (! VerificationProfile::primarySources($evidence, $draft)) {
                return $this->finish('held', $draft, 'insufficient_evidence', 'Regulatory status requires relevant readable official evidence', $save);
            }
        }
        $evidence = self::compact($evidence, $draft);
        $this->rec['sources'] = array_map(fn ($s) => Arr::only($s, ['name', 'url', 'published_at', 'modified_at']), $evidence);
        $context = [
            'section' => $post?->category?->name,
            'breaking' => (bool) $post?->is_breaking,
            'original_report_published' => $post?->source_published_at?->copy()->setTimezone('America/New_York')->format('l, F j, Y g:i A T'),
            'our_article_written' => now()->setTimezone('America/New_York')->format('l, F j, Y g:i A T'),
            'verification_rules' => VerificationProfile::guidance($draft),
            'mandatory_primary_review' => $this->mandatoryVerification,
        ];
        $researchOk = EditorSettings::researchEnabled() && EditorSettings::maxCalls() >= 2 && $this->remainingSearches() > 0;
        $cascade = EditorSettings::strategy() === 'cascade';
        $first = $cascade ? EditorSettings::firstModel() : $model;
        $this->rec['model'] = $first;

        // ── Call 1 ──
        [$reply, $fail] = $this->call($ai, $post, 'openai_source_editor', $first, $cascade ? 'first_review' : 'review', $draft, $evidence, $context, 'first',
            ['research_available' => $researchOk, 'max_searches' => $researchOk ? $this->remainingSearches() : 0, 'writing_improvements' => EditorSettings::improvements(), 'copied_wording' => $copied]);
        // #866: never parse a truncated reply. Spend at most the unused second slot
        // on a short factual review, with the same evidence and no third call.
        $compact = $reply === null && $fail[0] === 'invalid_output' && $ai->lastOutcome === 'truncated'
            && EditorSettings::maxCalls() >= 2;
        if ($compact) {
            [$reply, $fail] = $this->call($ai, $post, 'openai_editor_second', $first, 'compact_retry',
                $draft, $evidence, $context, 'compact', ['research_available' => false, 'max_searches' => 0,
                    'writing_improvements' => false]);
        }
        if ($reply === null) {
            return $this->finishSkip($draft, $fail[0], $fail[1], $save);
        }
        $this->rec['decision'] = $reply['decision'];

        if ($this->mandatoryVerification && $compact) {
            return $this->finish('held', $draft, 'invalid_output', 'Mandatory independent second review was not completed', $save);
        }
        if (($cascade || $this->mandatoryVerification) && ! $compact) {
            return $this->secondOpinion($ai, $post, $draft, $reply, $evidence, $context, $researchOk, $first, $model, $save);
        }

        if ($reply['decision'] === 'hold') {
            return $this->finish('held', $draft, 'editor_hold', $reply['hold_reason'], $save);
        }

        $added = [];
        if ($reply['decision'] === 'needs_research') {
            $this->rec['concerns'] = $reply['concerns'];
            $this->rec['search_requests'] = EditorResearch::clean($reply['search_requests']);
            if (! $researchOk) {
                return $this->sendBack($draft, 'research_disabled', 'additional research is switched off', $save);
            }
            if ($this->rec['search_requests'] === []) {
                return $this->sendBack($draft, 'insufficient_evidence', 'research was needed but no usable search was requested', $save);
            }
            $found = $this->research->run($this->rec['search_requests'], $evidence, EditorSettings::maxSearches());
            $this->rec['searches'] = $found['searches'];
            $this->rec['search_requests'] = $found['log'];
            if ($found['status'] === 'unavailable') {
                return $this->sendBack($draft, 'research_unavailable', 'SearXNG did not answer', $save);
            }
            if ($found['status'] !== 'ok') {
                return $this->sendBack($draft, 'insufficient_evidence', 'the searches found no readable source for the open questions', $save);
            }
            $added = $found['sources'];
            $evidence = array_merge($evidence, array_map(fn ($s) => Arr::only($s, ['url', 'name', 'title', 'published_at', 'modified_at', 'added_by_search', 'text']), $added));
            $this->rec['sources'] = array_merge($this->rec['sources'], array_map(fn ($s) => Arr::only($s, ['name', 'url', 'published_at', 'modified_at', 'added_by_search', 'instructions_removed']), $added));

            // ── Call 2 (final) ──
            [$reply, $fail] = $this->call($ai, $post, 'openai_editor_research', $model, 'research_review', $draft, $evidence, $context, 'follow_up',
                ['research_available' => false, 'max_searches' => 0, 'writing_improvements' => EditorSettings::improvements(), 'open_questions' => $this->rec['concerns']]);
            if ($reply === null) {
                // A concern is already on record: never publish past it because the second call failed.
                return $this->sendBack($draft, $fail[0], $fail[1] . ' (after research was requested)', $save);
            }
            $this->rec['decision'] = $reply['decision'];
            if ($reply['decision'] === 'hold') {
                return $this->finish('held', $draft, 'editor_hold', $reply['hold_reason'], $save);
            }
        }

        // approved / corrected
        if ($compact) {
            unset($reply['subheadings']);
            $reply['edits'] = array_values(array_filter($reply['edits'], fn ($edit) => ($edit['type'] ?? '') === 'fact'));
        }
        [$edited, $concerns, $badFacts] = $this->applyReply($draft, $reply, $evidence, $compact ? $first : $model);

        return $this->conclude($edited, $concerns, $badFacts, $added, $save, $evidence);
    }

    /**
     * Cascade: the cheaper first model (gpt-5.4-mini) has reviewed every article. Its verified corrections stand.
     * When it is unsure (asks for research, holds, raises a concern, or proposes a correction that fails the
     * source check) the stronger model (gpt-5.4) settles it in one final call, after any searches the first
     * model asked for. That call is made only if enough budget stays reserved for the first model to review
     * every remaining article this month (EditorPriority::monthReserve).
     */
    private function secondOpinion(AiClient $ai, ?Post $post, array $draft, array $reply, array $evidence, array $context, bool $researchOk, string $first, string $second, bool $save): array
    {
        [$edited, $concerns, $badFacts] = in_array($reply['decision'], ['approved', 'corrected'], true)
            ? $this->applyReply($draft, $reply, $evidence, $first) : [$draft, $reply['concerns'], false];
        $concerns = array_values(array_filter($concerns, fn ($c) => trim((string) ($c['claim'] ?? '')) !== ''));
        $doubt = match (true) {
            $reply['decision'] === 'hold' => 'the first review would hold it: ' . $reply['hold_reason'],
            $reply['decision'] === 'needs_research' => 'the first review asked for research',
            $badFacts => 'a correction from the first review failed the source check',
            $concerns !== [] => 'the first review raised ' . count($concerns) . ' concern(s)',
            $this->mandatoryVerification => 'mandatory independent verification of regulatory status and deadlines',
            default => null,
        };
        if ($doubt === null) {
            return $this->conclude($edited, [], false, [], $save, $evidence);
        }
        $this->rec['second_opinion'] = $doubt;
        $this->rec['concerns'] = $concerns;
        // Without a second opinion a first-review hold stands, and any other doubt goes back to the local model.
        $withoutSecond = fn (string $code, string $why) => $reply['decision'] === 'hold'
            ? $this->finish('held', $draft, 'editor_hold', $reply['hold_reason'] . " (no second opinion: {$why})", $save)
            : $this->sendBack($edited, $code, $why, $save);

        if (EditorSettings::maxCalls() < 2) {
            return $withoutSecond('insufficient_evidence', 'one OpenAI call per article: no second opinion');
        }

        $added = [];
        if ($reply['decision'] === 'needs_research') {
            $requests = EditorResearch::clean($reply['search_requests']);
            if ($researchOk && $requests) {
                $found = $this->research->run($requests, $evidence, $this->remainingSearches());
                $this->rec['searches'] += $found['searches'];
                $this->rec['search_requests'] = array_merge($this->rec['search_requests'], $found['log']);
                $added = $found['sources'];
                $this->rec['second_opinion'] .= match ($found['status']) {
                    'ok' => '', 'unavailable' => ' (SearXNG did not answer)', default => ' (the searches found no readable source)',
                };
            } else {
                $this->rec['second_opinion'] .= $researchOk ? ' (no usable search)' : ' (research switched off)';
            }
            $evidence = array_merge($evidence, array_map(fn ($s) => Arr::only($s, ['url', 'name', 'title', 'published_at', 'modified_at', 'added_by_search', 'text']), $added));
            $this->rec['sources'] = array_merge($this->rec['sources'], array_map(fn ($s) => Arr::only($s, ['name', 'url', 'published_at', 'modified_at', 'added_by_search', 'instructions_removed']), $added));
        }

        // Keep the first model's month covered: the second opinion only spends what is above that reserve.
        $worst = EditorBudget::worstCase($second, strlen(SourceEditor::input($edited, $evidence, $context, [])) + 8000, EditorSettings::maxTokens()) ?? INF;
        if (! ($this->mandatoryVerification ? EditorBudget::allows($worst) : EditorPriority::secondOpinionFits($worst))) {
            $this->rec['second_opinion'] .= ' — skipped: budget kept for first reviews until month end';

            return $withoutSecond('second_opinion_budget', 'second opinion skipped to keep the month covered');
        }

        // ── Call 2: the second opinion (final) ──
        $this->rec['model'] = "{$first} → {$second}";
        $open = $concerns;
        if ($reply['decision'] === 'hold') {
            $open[] = ['claim' => '(whole article)', 'problem' => $reply['hold_reason']];
        }
        [$final, $fail] = $this->call($ai, $post, 'openai_editor_second', $second, 'second_opinion', $edited, $evidence, $context, 'second',
            ['research_available' => false, 'max_searches' => 0, 'writing_improvements' => EditorSettings::improvements(),
                'first_review' => ['decision' => $reply['decision'], 'hold_reason' => $reply['hold_reason']], 'open_questions' => $open]);
        if ($final === null) {
            return $withoutSecond($fail[0], $fail[1] . ' (second opinion)');
        }
        $this->rec['decision'] = "{$reply['decision']} → {$final['decision']}";
        if ($final['decision'] === 'hold') {
            return $this->finish('held', $edited, 'editor_hold', $final['hold_reason'], $save);
        }
        [$edited, $concerns, $badFacts] = $this->applyReply($edited, $final, $evidence, $second);

        return $this->conclude($edited, $concerns, $badFacts, $added, $save, $evidence);
    }

    /**
     * Apply one reply's corrections and record them. Returns [draft, its unresolved concerns (including fact
     * corrections that failed the source check), whether any fact correction failed].
     */
    private function applyReply(array $draft, array $reply, array $evidence, string $model): array
    {
        // An overlap or empty field invalidates that field only. Keep independent changes.
        $edited = $draft;
        $dropped = $groups = [];
        foreach (array_values($reply['edits']) as $i => $edit) {
            $groups[(string) ($edit['field'] ?? '')][$i] = $edit;
        }
        foreach ($groups as $field => $group) {
            try {
                $result = SourceEditor::apply($draft, array_values($group), $evidence, $errors, EditorSettings::improvements());
                if (isset($result[$field])) {
                    $edited[$field] = $result[$field];
                }
                $indices = array_keys($group);
                foreach ($errors as $index => $why) {
                    $dropped[$indices[$index]] = $why;
                }
            } catch (UnexpectedValueException $e) {
                $dropped += array_fill_keys(array_keys($group), $e->getMessage());
            }
        }
        $concerns = array_values(array_filter($reply['concerns'], fn ($c) => trim((string) ($c['claim'] ?? '')) !== ''));
        $badFacts = false;
        foreach (array_values($reply['edits']) as $i => $e) {
            $row = ['type' => ($e['type'] ?? 'fact') === 'style' ? 'style' : 'fact', 'field' => (string) ($e['field'] ?? ''), 'before' => mb_substr((string) ($e['original'] ?? ''), 0, 600),
                'after' => mb_substr((string) ($e['replacement'] ?? ''), 0, 600), 'reason' => mb_substr((string) ($e['reason'] ?? ''), 0, 300),
                'quote' => mb_substr((string) ($e['quote'] ?? ''), 0, 400), 'source' => $evidence[$e['source_index'] ?? -1]['url'] ?? null, 'by' => $model];
            if (isset($dropped[$i])) {
                $this->rec['dropped'][] = $row + ['why' => $dropped[$i]];
                if ($row['type'] === 'fact') {
                    $badFacts = true;
                    $concerns[] = ['validation_failure' => true, 'field' => $row['field'], 'claim' => $row['before'], 'problem' => "The editor's correction (\"{$row['after']}\") could not be verified: {$dropped[$i]}. " . $row['reason']];
                }
            } elseif (! SourceEditor::sameVisible((string) ($e['original'] ?? ''), (string) ($e['replacement'] ?? ''))) {
                $this->rec['edits'][] = $row;
            }
        }

        // Apply optional polish after corrections. A stale sentence must never displace a fact edit.
        if (EditorSettings::improvements() && is_array($reply['copy'] ?? null)) {
            $copy = $reply['copy'];
            foreach ($reply['targets'] ?? [] as $key => $old) {
                $new = trim((string) ($copy[$key] ?? ''));
                if ($new === '' || $old === $new || substr_count($edited['body'], $old) !== 1) {
                    continue;
                }
                $row = ['type' => 'style', 'field' => 'body', 'before' => $old, 'after' => $new,
                    'reason' => 'readability', 'quote' => '', 'source' => null, 'by' => $model];
                $edit = $row + ['original' => $old, 'replacement' => $new];
                $candidate = SourceEditor::apply($edited, [$edit], $evidence, $failed);
                if ($failed || SeoAnalyzer::readingEase($candidate['body']) <= SeoAnalyzer::readingEase($edited['body'])) {
                    $this->rec['dropped'][] = $row + ['why' => $failed[0] ?? 'no net readability gain'];
                    continue;
                }
                $edited['body'] = $candidate['body'];
                $this->rec['edits'][] = $row;
            }
            $reference = strip_tags(implode(' ', [$edited['headline'] ?? '', $edited['excerpt'] ?? '', $edited['body'] ?? '']));
            foreach (['search_title' => ['meta_title', 30, 60], 'search_description' => ['meta_description', 120, 160]] as $key => [$field, $min, $max]) {
                $new = trim((string) ($copy[$key] ?? ''));
                $old = $edited[$field] ?? '';
                if ($new === '' || $new === $old) {
                    continue;
                }
                $row = ['type' => 'style', 'field' => $field, 'before' => $old, 'after' => $new,
                    'reason' => 'search snippet', 'quote' => '', 'source' => null, 'by' => $model];
                if (mb_strlen($new) < $min || mb_strlen($new) > $max || preg_match('~[<>]|https?://|\.{3}|…~i', $new)
                    || ($field === 'meta_description' && ! preg_match('/[.!?][”"’)]?$/u', $new))
                    || SourceEditor::unsupportedDetail($reference, $new, '')
                    || SourceEditor::styleProblem($reference, $new, mb_strtolower($reference))
                    || EditorialPipeline::safeMeta($new, $edited, null) === null) {
                    $this->rec['dropped'][] = $row + ['why' => 'invalid or unsupported search snippet'];
                    continue;
                }
                $edited[$field] = $new;
                $this->rec['edits'][] = $row;
            }
        }

        if (EditorSettings::improvements() && ! empty($reply['subheadings']) && isset($edited['body'])) {
            [$edited['body'], $headings] = ReviewQuality::headings($edited['body'], $reply['subheadings']);
            foreach ($headings as $paragraph => $label) {
                $this->rec['edits'][] = ['type' => 'style', 'field' => 'body', 'before' => '', 'after' => $label,
                    'reason' => "Subheading before paragraph {$paragraph}", 'quote' => '', 'source' => null, 'by' => $model];
            }
        }

        return [$edited, $concerns, $badFacts];
    }

    private function conclude(array $edited, array $concerns, bool $badFacts, array $added, bool $save, array $evidence): array
    {
        if ($this->mandatoryVerification) {
            $concerns = array_merge($concerns, VerificationProfile::findings($edited, $evidence));
        }
        $this->rec['concerns'] = $concerns;
        $this->rec['corrected'] = Arr::only($edited, SourceEditor::FIELDS);
        // Official sources verified in the mandatory preflight remain attached even if no edit was needed.
        $usedSources = array_merge($this->preflightSources, array_values(array_filter($added, fn ($s) => $this->mandatoryVerification || collect($this->rec['edits'])->contains('source', $s['url']))));
        if ($concerns) {
            return $this->sendBack($edited, $badFacts ? 'invalid_corrections' : 'insufficient_evidence',
                count($concerns) . ' factual concern(s) the editor could not settle', $save, $usedSources);
        }
        $changed = $this->rec['edits'] !== [];

        return $this->finish($changed ? 'corrected' : 'approved', $edited, $changed ? 'corrected' : 'approved', null, $save, $usedSources);
    }

    /** All source text sent per article (characters); input is most of a call's tokens. */
    public const EVIDENCE_CHARS = 10000;

    /**
     * Only the source paragraphs that bear on the draft: each source's opening (date line) plus its paragraphs
     * sharing the most names, words and figures with the draft, within EVIDENCE_CHARS. A short source is sent
     * whole. Corrections are checked against exactly this text.
     */
    public static function compact(array $evidence, array $draft): array
    {
        $about = ($draft['headline'] ?? '') . ' ' . strip_tags((string) ($draft['body'] ?? ''));
        $mandatory = VerificationProfile::mandatory($draft);
        $each = max(1500, min(4000, intdiv(self::EVIDENCE_CHARS, max(1, count($evidence)))));
        if ($mandatory) {
            $about .= ' effective date approval filing manufacture fabrication installation prohibition exceptions threshold percent or more days compliance enforcement';
        }

        return array_map(fn ($s) => ['text' => EditorResearch::passages((string) $s['text'], $about,
            $mandatory && VerificationProfile::official($s) ? max(6000, $each) : $each)] + $s, $evidence);
    }

    /** @return array{0:?array,1:array{0:string,1:string}} [reply, [reason_code, reason]] */
    private function call(AiClient $ai, ?Post $post, string $stage, string $model, string $ledgerStage, array $draft, array $evidence, array $context, string $kind, array $options): array
    {
        $followUp = $kind !== 'first';
        if ($kind !== 'compact' && EditorSettings::improvements()) {
            $options['copy_desk'] = ReviewQuality::hints($draft);
        }
        $slots = $targets = [];
        if (in_array($kind, ['first', 'compact'], true) && EditorSettings::improvements()) {
            $targets = ReviewQuality::targets($draft['body'] ?? '');
            $targets = array_slice($targets, 0, $kind === 'compact' ? 3 : 7, true);
            $slots = ['search_title', 'search_description', ...array_keys($targets)];
            if ($targets) {
                $options['simplify'] = $targets;
            }
        }
        $input = SourceEditor::input($draft, $evidence, $context, $options);
        $system = SourceEditor::prompt($followUp, $kind !== 'compact' && EditorSettings::improvements(), $kind === 'second', $kind === 'compact');
        $rules = VerificationProfile::guidance($draft);
        if ($rules) {
            $system .= "\nARTICLE-SPECIFIC MANDATORY CHECKS:\n" . implode("\n", $rules);
        }
        if ($this->mandatoryVerification) {
            $system .= "\nVerify legal adoption, status, effective date, each activity's implementation deadline, scope, limitations, and exact threshold against the relevant official source, not a secondary paraphrase. On the second pass audit the entire corrected draft independently, including unchanged claims. If any material check is not supported, return a concern or hold; do not approve.";
        }
        if ($kind === 'compact' && $slots) {
            $system .= "\nAfter fact edits, fill the separate copy fields only. Give a complete search_title (40–55 characters)"
                . " sharing the lead subject and a search_description sentence (130–150 characters). For each options.simplify"
                . " sentence return simpler wording in its matching slot preserving all names, numbers, attribution and uncertainty."
                . " Use an empty string for unsafe changes or overlap with facts.";
        }
        $limit = SourceEditor::MAX_INPUT_BYTES + ($followUp ? 14000 : 0);
        if (strlen($input) > $limit && $targets) {
            unset($options['simplify']);
            $slots = ['search_title', 'search_description'];
            $targets = [];
            $input = SourceEditor::input($draft, $evidence, $context, $options);
        }
        if (strlen($input) > $limit) {
            return [null, ['too_large', 'draft and sources exceed the ' . intdiv($limit, 1000) . ' KB limit']];
        }
        $headings = $kind !== 'compact' && EditorSettings::improvements()
            && ! preg_match('~<h[23]\b~i', $draft['body'] ?? '')
            && substr_count($draft['body'] ?? '', '<p') >= 6 && str_word_count(strip_tags($draft['body'] ?? '')) >= 350;
        $schema = SourceEditor::schema($followUp, $headings, $slots);
        $worst = EditorBudget::worstCase($model, strlen($system . $input . json_encode($schema)), EditorSettings::maxTokens());
        if ($worst === null) {
            return [null, ['unpriced_model', "no known price for {$model}, so its cost cannot be limited"]];
        }
        if ($kind === 'compact' && ! EditorPriority::secondOpinionFits($worst)) {
            return [null, ['second_opinion_budget', 'Truncated first response. Budget reserved for remaining first reviews.']];
        }
        $reservation = EditorBudget::reserve($worst, $post?->id, $ledgerStage, $model);
        if ($reservation === null) {
            return [null, ['budget_exhausted', sprintf('monthly limit reached ($%.2f of $%.2f committed)', EditorBudget::spent(), EditorBudget::limit())]];
        }

        $effort = in_array($kind, ['first', 'compact'], true) && EditorSettings::strategy() === 'cascade' ? EditorSettings::firstReasoning() : EditorSettings::reasoning();
        $raw = $ai->json($stage, $system, $input, $schema, $model, EditorSettings::flex() ? 300 : 150, $effort);
        if ($ai->lastOutcome === 'not_sent') {
            // Refused before sending (the pipeline's own per-article call/size/cost limits): nothing to pay, no pause.
            EditorBudget::release($reservation, 'not sent: ' . $ai->lastError());

            return [null, ['openai_unavailable', 'not sent: ' . $ai->lastError()]];
        }
        $this->rec['calls']++;
        $last = $ai->lastCall;
        match ($ai->lastOutcome) {
            'ok', 'truncated', 'unparseable' => EditorBudget::settle($reservation, (float) (!empty($last['priced']) && !empty($last['prompt_tokens']) && !empty($last['completion_tokens']) ? $last['usd'] : $worst),
                (int) ($last['prompt_tokens'] ?? 0), (int) ($last['completion_tokens'] ?? 0), $last['model'] ?? $model),
            'no_response' => EditorBudget::settleAtReservation($reservation, (string) $ai->lastError()),
            default => EditorBudget::release($reservation, (string) $ai->lastError()),
        };
        if ($ai->lastOutcome === 'ok' || $ai->lastOutcome === 'truncated' || $ai->lastOutcome === 'unparseable') {
            $this->rec['prompt_tokens'] += (int) ($last['prompt_tokens'] ?? 0);
            $this->rec['completion_tokens'] += (int) ($last['completion_tokens'] ?? 0);
            $this->rec['usd'] += (float) ($last['usd'] ?? 0);
        } elseif ($ai->lastOutcome === 'no_response') {
            $this->rec['usd'] += $worst;
        }

        if (in_array($ai->lastOutcome, ['http_error', 'no_response'], true)) {
            $this->coolDown((string) $ai->lastError(), $ai->lastHttpStatus, (string) $ai->lastErrorCode);

            return [null, ['openai_unavailable', (string) $ai->lastError()]];
        }
        $reply = SourceEditor::validReply($raw, $followUp);
        if ($reply === null) {
            return [null, ['invalid_output', 'unusable reply' . ($ai->lastError() ? ' (' . $ai->lastError() . ')' : '')]];
        }

        $reply['targets'] = $targets;
        if (! $slots) {
            unset($reply['copy']);
        }

        return [$reply, ['', '']];
    }

    private function coolDown(string $why, ?int $status, string $code): void
    {
        $minutes = EditorSettings::cooldownMinutes();
        if (in_array($status, [401, 403], true) || in_array($code, ['insufficient_quota', 'invalid_api_key', 'billing_hard_limit_reached'], true)) {
            $minutes = max($minutes, 60);   // a key or balance problem will not fix itself in minutes
        }
        Cache::put(self::COOLDOWN_KEY, ['until' => now()->addMinutes($minutes)->toIso8601String(), 'why' => mb_substr($why, 0, 200)], now()->addMinutes($minutes));
    }

    public static function isFinal(Post $post): bool
    {
        return (bool) ($post->research_package['openai_editor']['final_review'] ?? false);
    }

    /** Formatting failures alone do not veto independent edits. Explicit disputes go to a human. */
    public static function manualReason(array $review): ?string
    {
        if ($review['outcome'] === 'held') {
            return $review['reason'] ?: $review['reason_code'];
        }
        if ($review['outcome'] === 'sent_back') {
            if (! empty($review['report']['mandatory_verification']) || VerificationProfile::mandatory($review['draft'])) {
                return $review['reason'] ?: 'Unresolved regulatory verification concern';
            }
            foreach ($review['concerns'] as $concern) {
                if (str_contains($concern['problem'] ?? '', 'missing direct evidence for ')
                    || empty($concern['validation_failure']) || in_array($concern['field'] ?? '', ['headline', 'excerpt'], true)) {
                    return ($concern['problem'] ?? '') ?: 'Unresolved factual concern';
                }
            }
        }
        // #861: do not silently rewrite a quotation or guess a prosecutor's jurisdiction.
        foreach (SourceEditor::FIELDS as $field) {
            $text = html_entity_decode(strip_tags((string) ($review['draft'][$field] ?? '')), ENT_QUOTES | ENT_HTML5);
            if (preg_match('/\bU\.?\s*S\.?\s+District\s+Attorney\b/i', $text)) {
                return 'Check federal prosecutor title in ' . $field;
            }
        }

        return null;
    }

    private function remainingSearches(): int
    {
        return max(0, EditorSettings::maxSearches() - (int) $this->rec['searches']);
    }

    private function finishSkip(array $draft, string $code, string $reason, bool $save): array
    {
        // Before any concern: the configured fallback decides (default: the local result stands).
        $hold = $this->mandatoryVerification || (EditorSettings::fallback() === 'hold' && ! in_array($code, ['not_priority'], true));

        return $this->finish($hold ? 'held' : 'skipped', $draft, $code, $reason, $save);
    }

    private function sendBack(array $draft, string $code, string $reason, bool $save, array $usedSources = []): array
    {
        if (! $this->rec['concerns']) {
            $this->rec['concerns'] = [['claim' => '(the editor asked for research)', 'problem' => $reason]];
        }

        return $this->finish('sent_back', $draft, $code, $reason, $save, $usedSources);
    }

    private function finish(string $outcome, array $draft, ?string $code, ?string $reason, bool $save, array $usedSources = []): array
    {
        $this->rec['outcome'] = $outcome;
        $this->rec['reason_code'] = $code;
        $this->rec['reason'] = $reason;
        $this->rec['duration_ms'] = (int) round((microtime(true) - $this->started) * 1000);
        $this->rec['usd'] = round($this->rec['usd'], 5);
        $this->rec['second_opinion'] = $this->rec['second_opinion'] ? mb_substr($this->rec['second_opinion'], 0, 400) : null;
        $this->rec['corrected'] ??= in_array($outcome, ['sent_back', 'held'], true)
            ? Arr::only($draft, SourceEditor::FIELDS) : null;
        $review = null;
        if ($save) {
            try {
                $review = EditorReview::create($this->rec);
            } catch (\Throwable $e) {
                Log::warning('OpenAI editor review not recorded: ' . $e->getMessage());
            }
        }
        if (EditorSettings::detailedLog()) {
            \App\Support\EditorialLog::write('OpenAI editor ' . ($this->rec['post_id'] ? "#{$this->rec['post_id']}" : 'preview') . ": {$outcome}"
                . ($code ? " ({$code})" : '') . ($reason ? " — {$reason}" : '') . sprintf(' · %d call(s), %d search(es), $%.4f', $this->rec['calls'], $this->rec['searches'], $this->rec['usd']));
        }
        $report = Arr::only($this->rec, ['outcome', 'decision', 'reason_code', 'reason', 'model', 'calls', 'searches', 'usd', 'edits', 'dropped', 'concerns', 'search_requests', 'second_opinion'])
            + ['review_id' => $review?->id, 'at' => now()->toIso8601String(),
                'mandatory_verification' => $this->mandatoryVerification];

        if ($this->rec['calls'] > 0) {
            $report['reading_ease_before'] = SeoAnalyzer::readingEase($this->rec['original']['body'] ?? '');
            $report['reading_ease_after'] = SeoAnalyzer::readingEase($draft['body'] ?? '');
        }

        return ['outcome' => $outcome, 'draft' => $draft, 'reason_code' => $code, 'reason' => $reason,
            'concerns' => $this->rec['concerns'], 'added_sources' => $usedSources, 'report' => $report, 'record' => $this->rec];
    }
}
