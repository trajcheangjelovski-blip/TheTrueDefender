<?php

namespace App\Services;

use App\Models\EditorReview;
use App\Models\Post;
use App\Support\EditorBudget;
use App\Support\EditorPriority;
use App\Support\EditorSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * The OpenAI editor's review of one locally approved draft (gpt-5.4 by default). Ollama stays the writer and
 * the publisher; this is an optional senior editor.
 *
 *   1. review the draft against its sources → approved | corrected | needs_research | hold
 *   2. needs_research → Laravel runs up to 2 SearXNG searches (EditorResearch) and fetches readable passages
 *   3. one final review with the new passages → approved | corrected | hold
 * At most 2 OpenAI calls per article attempt; no loops. Every call is reserved against the monthly budget
 * first (EditorBudget) and settled after.
 *
 * Outcomes for the pipeline:
 *   approved / corrected  → the (corrected) draft goes on to the local fact-check again and the usual gates
 *   held                  → manual review (central claim unsupported, or credible sources conflict)
 *   sent_back             → OpenAI raised a concern it could not settle (research unavailable, budget, failed
 *                           second call, invalid correction...): never published as is; the concern goes back
 *                           to Ollama as fact-check findings for one re-researched rewrite (then manual review)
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

    public function __construct(private EditorResearch $research) {}

    /**
     * @param  bool  $save  false for previews: nothing is stored on the post (the ledger still records real spend)
     * @return array{outcome:string, draft:array, reason_code:?string, reason:?string, concerns:array, added_sources:array, report:array}
     */
    public function review(AiClient $ai, ?Post $post, array $draft, array $sources, array $fc = [], bool $save = true): array
    {
        $this->started = microtime(true);
        $model = EditorSettings::model();
        $this->rec = ['post_id' => $post?->id, 'model' => $model, 'calls' => 0, 'searches' => 0, 'prompt_tokens' => 0,
            'completion_tokens' => 0, 'usd' => 0.0, 'original' => Arr::only($draft, SourceEditor::FIELDS), 'edits' => [],
            'dropped' => [], 'concerns' => [], 'search_requests' => [], 'sources' => []];

        if (blank(EditorSettings::key())) {
            return $this->finishSkip($draft, 'no_key', 'no OpenAI editor key configured', $save);
        }
        if ($until = Cache::get(self::COOLDOWN_KEY)) {
            return $this->finishSkip($draft, 'cooldown', 'paused after an OpenAI failure until ' . ($until['until'] ?? '?') . ': ' . ($until['why'] ?? ''), $save);
        }
        $reasons = EditorPriority::reasons($post, $draft, $fc);
        $this->rec['priority'] = $reasons !== [];
        $this->rec['priority_reasons'] = $reasons;
        $mode = EditorSettings::priorityMode();
        if (! $reasons && ($mode === 'priority' || ($mode === 'auto' && EditorPriority::budgetShort()))) {
            return $this->finishSkip($draft, 'not_priority', $mode === 'priority' ? 'priority articles only' : 'budget saved for priority articles this month', $save);
        }

        $evidence = array_values(array_filter($sources, fn ($s) => trim((string) ($s['text'] ?? '')) !== ''));
        $evidence = array_map(fn ($s) => Arr::only($s, ['url', 'name', 'title', 'published_at', 'modified_at', 'text']), $evidence);
        if (! $evidence) {
            return $this->finishSkip($draft, 'no_evidence', 'no readable source passages', $save);
        }
        $this->rec['sources'] = array_map(fn ($s) => Arr::only($s, ['name', 'url', 'published_at', 'modified_at']), $evidence);
        $context = [
            'section' => $post?->category?->name,
            'breaking' => (bool) $post?->is_breaking,
            'original_report_published' => $post?->source_published_at?->copy()->setTimezone('America/New_York')->format('l, F j, Y g:i A T'),
            'our_article_written' => now()->setTimezone('America/New_York')->format('l, F j, Y g:i A T'),
        ];
        $researchOk = EditorSettings::researchEnabled() && EditorSettings::maxCalls() >= 2 && EditorSettings::maxSearches() > 0;

        // ── Call 1 ──
        [$reply, $fail] = $this->call($ai, $post, 'openai_source_editor', $draft, $evidence, $context, false,
            ['research_available' => $researchOk, 'max_searches' => $researchOk ? EditorSettings::maxSearches() : 0, 'writing_improvements' => EditorSettings::improvements()]);
        if ($reply === null) {
            return $this->finishSkip($draft, $fail[0], $fail[1], $save);
        }
        $this->rec['decision'] = $reply['decision'];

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
            [$reply, $fail] = $this->call($ai, $post, 'openai_editor_research', $draft, $evidence, $context, true,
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
        try {
            $edited = SourceEditor::apply($draft, $reply['edits'], $evidence, $dropped, EditorSettings::improvements());
        } catch (UnexpectedValueException $e) {
            $edited = $draft;
            $dropped = array_fill_keys(array_keys($reply['edits']), $e->getMessage());
        }
        foreach ($reply['edits'] as $i => $e) {
            $row = ['type' => $e['type'] ?? 'fact', 'field' => (string) ($e['field'] ?? ''), 'before' => mb_substr((string) ($e['original'] ?? ''), 0, 600),
                'after' => mb_substr((string) ($e['replacement'] ?? ''), 0, 600), 'reason' => mb_substr((string) ($e['reason'] ?? ''), 0, 300),
                'quote' => mb_substr((string) ($e['quote'] ?? ''), 0, 400), 'source' => $evidence[$e['source_index'] ?? -1]['url'] ?? null];
            if (isset($dropped[$i])) {
                $this->rec['dropped'][] = $row + ['why' => $dropped[$i]];
            } else {
                $this->rec['edits'][] = $row;
            }
        }
        $concerns = array_values(array_filter($reply['concerns'], fn ($c) => trim((string) ($c['claim'] ?? '')) !== ''));
        foreach ($this->rec['dropped'] as $d) {
            if ($d['type'] === 'fact') {
                $concerns[] = ['claim' => $d['before'], 'problem' => "The editor's correction (\"{$d['after']}\") could not be verified: {$d['why']}. " . $d['reason']];
            }
        }
        $this->rec['concerns'] = $concerns;
        $this->rec['corrected'] = Arr::only($edited, SourceEditor::FIELDS);
        $usedSources = array_values(array_filter($added, fn ($s) => collect($this->rec['edits'])->contains('source', $s['url'])));

        if ($concerns) {
            $code = collect($this->rec['dropped'])->contains('type', 'fact') ? 'invalid_corrections' : 'insufficient_evidence';

            return $this->sendBack($edited, $code, count($concerns) . ' factual concern(s) the editor could not settle', $save, $usedSources);
        }
        $changed = $this->rec['edits'] !== [];

        return $this->finish($changed ? 'corrected' : 'approved', $edited, $changed ? 'corrected' : 'approved', null, $save, $usedSources);
    }

    /** Turn unresolved concerns into fact-check findings, so the existing rewrite loop re-researches them with Ollama. */
    public static function concernsAsFactCheck(array $fc, array $concerns): array
    {
        $issues = (array) ($fc['issues'] ?? []);
        foreach ($concerns as $c) {
            $issues[] = ['severity' => 'critical', 'claim' => mb_substr((string) ($c['claim'] ?? ''), 0, 300),
                'problem' => 'OpenAI editor: ' . mb_substr((string) ($c['problem'] ?? ''), 0, 500),
                'fix' => 'Re-check this claim against the sources (search for current reporting); correct it, attribute it, or remove it if no source confirms it.',
                'source' => 'openai_editor'];
        }

        return ['verdict' => 'needs_rewrite', 'issues' => $issues, 'critical' => count(array_filter($issues, fn ($i) => ($i['severity'] ?? '') === 'critical')),
            'openai_concerns' => count($concerns)] + $fc;
    }

    /** @return array{0:?array,1:array{0:string,1:string}} [reply, [reason_code, reason]] */
    private function call(AiClient $ai, ?Post $post, string $stage, array $draft, array $evidence, array $context, bool $followUp, array $options): array
    {
        $model = EditorSettings::model();
        $input = SourceEditor::input($draft, $evidence, $context, $options);
        $system = SourceEditor::prompt($followUp, EditorSettings::improvements());
        $limit = SourceEditor::MAX_INPUT_BYTES + ($followUp ? 14000 : 0);
        if (strlen($input) > $limit) {
            return [null, ['too_large', 'draft and sources exceed the ' . intdiv($limit, 1000) . ' KB limit']];
        }
        $schema = SourceEditor::schema($followUp);
        $worst = EditorBudget::worstCase($model, strlen($system . $input . json_encode($schema)), EditorSettings::maxTokens());
        if ($worst === null) {
            return [null, ['unpriced_model', "no known price for {$model}, so its cost cannot be limited"]];
        }
        $reservation = EditorBudget::reserve($worst, $post?->id, $followUp ? 'research_review' : 'review', $model);
        if ($reservation === null) {
            return [null, ['budget_exhausted', sprintf('monthly limit reached ($%.2f of $%.2f committed)', EditorBudget::spent(), EditorBudget::limit())]];
        }

        $raw = $ai->json($stage, $system, $input, $schema, $model, EditorSettings::flex() ? 300 : 150, EditorSettings::reasoning());
        if ($ai->lastOutcome === 'not_sent') {
            // Refused before sending (the pipeline's own per-article call/size/cost limits): nothing to pay, no pause.
            EditorBudget::release($reservation, 'not sent: ' . $ai->lastError());

            return [null, ['openai_unavailable', 'not sent: ' . $ai->lastError()]];
        }
        $this->rec['calls']++;
        $last = $ai->lastCall;
        match ($ai->lastOutcome) {
            'ok', 'truncated', 'unparseable' => EditorBudget::settle($reservation, (float) ($last['priced'] ?? false ? $last['usd'] : $worst),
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

    private function finishSkip(array $draft, string $code, string $reason, bool $save): array
    {
        // Before any concern: the configured fallback decides (default: the local result stands).
        $hold = EditorSettings::fallback() === 'hold' && ! in_array($code, ['not_priority'], true);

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
        $this->rec['corrected'] ??= null;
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
        $report = Arr::only($this->rec, ['outcome', 'decision', 'reason_code', 'reason', 'model', 'calls', 'searches', 'usd', 'edits', 'dropped', 'concerns', 'search_requests'])
            + ['review_id' => $review?->id, 'at' => now()->toIso8601String()];

        return ['outcome' => $outcome, 'draft' => $draft, 'reason_code' => $code, 'reason' => $reason,
            'concerns' => $this->rec['concerns'], 'added_sources' => $usedSources, 'report' => $report, 'record' => $this->rec];
    }
}
