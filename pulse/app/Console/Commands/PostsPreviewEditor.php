<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\OpenAiEditor;
use App\Support\EditorBudget;
use App\Support\EditorSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Preview the OpenAI editor on one article without saving or publishing anything.
 *   --mock      no OpenAI call at all: a canned reply that asks for research, then approves (free; SearXNG and the
 *               page fetches are real, since they cost nothing). Shows the research flow end to end.
 *   (default)   REAL, PAID call(s) with the saved key, counted against the monthly limit.
 *   --research  allow the additional SearXNG research for this run (even if switched off in the settings).
 */
class PostsPreviewEditor extends Command
{
    protected $signature = 'posts:preview-editor {post : Article ID} {--research : Allow the additional SearXNG research for this preview} {--mock : Free: fake OpenAI replies, nothing billed}';

    protected $description = 'Preview what the OpenAI editor would do to one article (nothing is saved). Without --mock it makes REAL, PAID OpenAI calls counted in the monthly limit.';

    public function handle(EditorialPipeline $pipeline, OpenAiEditor $editor): int
    {
        $post = Post::findOrFail($this->argument('post'));
        $draft = ['headline' => $post->title] + $post->only(['body', 'excerpt', 'social_text', 'meta_title', 'meta_description']);
        $mock = (bool) $this->option('mock');
        EditorSettings::$override = ['openai_editor_priority_mode' => 'all']
            + ($this->option('research') ? ['openai_editor_research' => '1', 'openai_editor_max_calls' => '2'] : []);

        if ($mock) {
            $this->warn('MOCK PREVIEW: OpenAI is not called and nothing is billed; the replies are canned.');
            EditorSettings::$override[EditorSettings::KEY_SETTING] = null;
            config(['services.openai.editor_key' => 'sk-mock-preview-0000']);
            Http::fake(['api.openai.com/*' => function ($request) {
                // Any call after the first (research follow-up or second opinion) is the final one: approve.
                $research = data_get($request->data(), 'response_format.json_schema.name') !== 'openai_source_editor';
                $reply = $research
                    ? ['decision' => 'approved', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [], 'edits' => []]
                    : ['decision' => 'needs_research', 'hold_reason' => '', 'edits' => [],
                        'concerns' => [['claim' => '(mock) the main event', 'problem' => 'check for later reporting']],
                        'search_requests' => [['query' => $this->mockQuery(), 'reason' => 'mock preview', 'claim' => '(mock) the main event',
                            'preferred_source_type' => 'any', 'date_range' => 'last_7_days']]];

                return Http::response(['model' => data_get($request->data(), 'model'), 'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0],
                    'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($reply)]]]]);
            }]);   // only OpenAI is faked: SearXNG and the page fetches are real (and free)
            EditorSettings::$override['openai_editor_monthly_usd'] = '1000';
            DB::beginTransaction();   // the mock leaves no ledger rows behind
        } else {
            $this->warn('REAL PREVIEW: this makes paid OpenAI call(s) (' . (EditorSettings::strategy() === 'cascade' ? EditorSettings::firstModel() . ', then ' . EditorSettings::model() . ' only if needed' : EditorSettings::model()) . '), counted against the monthly limit. Nothing is saved to the article.');
        }

        try {
            $result = $editor->review(new AiClient(maxCalls: 2), $post, $draft, $pipeline->recordedEvidence($post), [], save: false);
        } finally {
            if ($mock) {
                DB::rollBack();
            }
            EditorSettings::$override = [];
        }
        $r = $result['report'];

        $this->line('');
        $this->line('Outcome: ' . strtoupper($result['outcome']) . ($r['decision'] ?? null ? " (OpenAI decision: {$r['decision']})" : '')
            . ($result['reason_code'] ? ' — ' . (OpenAiEditor::REASONS[$result['reason_code']] ?? $result['reason_code']) : ''));
        if ($result['reason']) {
            $this->line("  {$result['reason']}");
        }
        foreach ($r['search_requests'] ?? [] as $q) {
            $this->line("Search: \"{$q['query']}\" ({$q['date_range']}, {$q['preferred_source_type']}) → " . ($q['results'] ?? 0) . ' results, ' . ($q['used'] ?? 0) . ' used' . (isset($q['note']) ? " — {$q['note']}" : ''));
        }
        foreach ($r['edits'] ?? [] as $e) {
            $this->output->writeln(strtoupper($e['type'] . ' · ' . $e['field']) . "\n  BEFORE: {$e['before']}\n  AFTER:  " . ($e['after'] === '' ? '(deleted)' : $e['after']) . "\n  WHY:    {$e['reason']}\n");
        }
        foreach ($r['dropped'] ?? [] as $d) {
            $this->warn("Rejected correction ({$d['field']}): {$d['why']}");
        }
        foreach ($result['concerns'] as $c) {
            $this->warn("Unresolved concern: \"{$c['claim']}\" — {$c['problem']}");
        }
        $this->line(sprintf('%s · %d call(s) · %d search(es) · this preview $%.4f · this month $%.2f of $%.2f',
            $mock ? 'MOCK' : ($r['model'] ?? '?'), $r['calls'] ?? 0, $r['searches'] ?? 0, $mock ? 0 : ($r['usd'] ?? 0), EditorBudget::spent(), EditorBudget::limit()));

        return in_array($result['outcome'], ['approved', 'corrected'], true) ? self::SUCCESS : self::FAILURE;
    }

    private function mockQuery(): string
    {
        $post = Post::find($this->argument('post'));

        return \Illuminate\Support\Str::limit((string) $post?->title, 90, '');
    }
}
