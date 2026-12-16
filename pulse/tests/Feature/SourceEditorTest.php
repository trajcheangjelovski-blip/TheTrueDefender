<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AiClient;
use App\Services\EditorSkipped;
use App\Services\SourceEditor;
use App\Support\EditorBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UnexpectedValueException;

class SourceEditorTest extends TestCase
{
    use RefreshDatabase;

    private function reply(array $decision, array $extra = []): void
    {
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response($extra + [
            'model' => 'gpt-5.4', 'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 80],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($decision)]]],
        ])]);
    }

    public function test_editor_uses_gpt_5_4_on_its_own_endpoint_and_accounts_for_one_call(): void
    {
        Setting::put('ai_base_url', 'http://ollama.test/v1');
        config(['services.openai.editor_key' => 'test-editor-only']);
        $this->reply(['hold_reason' => '', 'edits' => [['field' => 'body', 'original' => '47 seats', 'replacement' => '21 seats',
            'source_index' => 0, 'quote' => 'The party won 21 seats.']]]);
        $ai = new AiClient;
        $editor = new SourceEditor;
        $edited = $editor->edit($ai, ['body' => '<p>The party won 47 seats.</p>'],
            [['text' => 'The party won 21 seats.', 'url' => 'https://example.org/results']]);
        $this->assertSame('<p>The party won 21 seats.</p>', $edited['body']);
        $this->assertSame('corrected', $editor->report['status']);
        $this->assertSame([['field' => 'body', 'before' => '47 seats', 'after' => '21 seats']], $editor->report['edits']);
        $this->assertSame(1, $ai->usage()['by_stage']['openai_source_editor']['calls']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer test-editor-only') && $request['model'] === 'gpt-5.4'
            && $request['max_completion_tokens'] === 3000 && ! isset($request['service_tier']));
        Http::assertSentCount(1);
    }

    public function test_each_call_is_added_to_the_months_spend(): void
    {
        config(['services.openai.editor_key' => 'k']);
        $this->reply(['hold_reason' => '', 'edits' => []]);
        (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
        // gpt-5.4: 400 in × $2.50 + 80 out × $15 per 1M = $0.0022
        $this->assertEqualsWithDelta(0.0022, EditorBudget::spent(), 0.000001);
        $this->assertStringEndsWith(now()->utc()->format('Y-m'), EditorBudget::key());
    }

    public function test_flex_requests_ask_for_flex_and_count_at_half_price(): void
    {
        config(['services.openai.editor_key' => 'k', 'services.openai.editor_flex' => true]);
        $this->reply(['hold_reason' => '', 'edits' => []], ['service_tier' => 'flex']);
        (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
        $this->assertEqualsWithDelta(0.0011, EditorBudget::spent(), 0.000001);
        Http::assertSent(fn (Request $request) => $request['service_tier'] === 'flex');
    }

    public function test_the_monthly_limit_skips_the_editor_without_a_call(): void
    {
        config(['services.openai.editor_key' => 'k']);
        Http::fake();
        Setting::put(EditorBudget::key(), '8.99');   // default limit $9
        $editor = new SourceEditor;
        try {
            $editor->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
            $this->fail('Over the limit the editor must not run.');
        } catch (EditorSkipped $e) {
            $this->assertStringContainsString('monthly limit reached', $e->getMessage());
        }
        $this->assertSame('skipped', $editor->report['status']);
        Http::assertNothingSent();
    }

    public function test_last_months_spend_does_not_count_against_this_month(): void
    {
        config(['services.openai.editor_key' => 'k']);
        Setting::put('openai_editor_usd_' . now()->utc()->subMonthNoOverflow()->format('Y-m'), '9.50');
        $this->reply(['hold_reason' => '', 'edits' => []]);
        (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
        Http::assertSentCount(1);
    }

    public function test_no_key_skips_without_a_call(): void
    {
        Http::fake();
        try {
            (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
            $this->fail('Without a key the editor must be skipped.');
        } catch (EditorSkipped $e) {
            $this->assertStringContainsString('no OpenAI editor key', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_model_without_a_known_price_is_never_called(): void
    {
        config(['services.openai.editor_key' => 'k']);
        Setting::put('openai_editor_model', 'some-unknown-model');
        Http::fake();
        try {
            (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
            $this->fail('An unpriced model cannot be kept under the limit.');
        } catch (EditorSkipped $e) {
            $this->assertStringContainsString('no known price', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_an_outage_skips_the_editor_after_one_attempt(): void
    {
        config(['services.openai.editor_key' => 'test-editor-only']);
        Http::fake(['*' => Http::response([], 503)]);
        $this->expectException(EditorSkipped::class);
        try {
            (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_a_hold_from_the_editor_is_not_a_skip(): void
    {
        config(['services.openai.editor_key' => 'k']);
        $this->reply(['hold_reason' => 'The sources disagree on who fired first.', 'edits' => []]);
        $editor = new SourceEditor;
        try {
            $editor->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
            $this->fail('A hold must be raised.');
        } catch (EditorSkipped) {
            $this->fail('A hold is not a skip.');
        } catch (UnexpectedValueException $e) {
            $this->assertSame('The sources disagree on who fired first.', $e->getMessage());
            $this->assertSame('held', $editor->report['status']);
        }
    }

    public function test_an_unsourced_replacement_is_dropped_and_the_proven_one_still_applies(): void
    {
        $result = SourceEditor::apply(['body' => '<p>Curry had an irregular heartbeat on Friday.</p>'], [
            ['field' => 'body', 'original' => 'an irregular heartbeat', 'replacement' => 'cardiomyopathy',
                'source_index' => 0, 'quote' => 'confirmed diagnosis'],
            ['field' => 'body', 'original' => 'Friday', 'replacement' => 'Thursday',
                'source_index' => 0, 'quote' => 'on Thursday'],
        ], [['text' => 'An irregular heartbeat prompted further tests on Thursday.']], $dropped);
        $this->assertSame('<p>Curry had an irregular heartbeat on Thursday.</p>', $result['body']);
        $this->assertSame([0 => 'no matching evidence passage'], $dropped);
    }

    public function test_a_deletion_can_remove_a_repeated_lead_without_touching_links(): void
    {
        $body = '<p>Repeated lead.</p><p>Read the <a href="/report">report</a>.</p>';
        $result = SourceEditor::apply(['body' => $body], [
            ['field' => 'body', 'original' => 'Repeated lead.', 'replacement' => '', 'source_index' => -1, 'quote' => ''],
        ], []);
        $this->assertSame('<p>Read the <a href="/report">report</a>.</p>', $result['body']);
    }

    public function test_a_citation_url_cannot_be_rewritten_by_an_edit(): void
    {
        $body = '<p><a href="/url">report</a></p>';
        $result = SourceEditor::apply(['body' => $body], [
            ['field' => 'body', 'original' => '/url', 'replacement' => '', 'source_index' => -1, 'quote' => ''],
        ], [], $dropped);
        $this->assertSame($body, $result['body']);
        $this->assertSame([0 => 'crossed markup'], $dropped);
    }

    public function test_overlapping_corrections_skip_the_editor(): void
    {
        config(['services.openai.editor_key' => 'k']);
        $this->reply(['hold_reason' => '', 'edits' => [
            ['field' => 'body', 'original' => 'won 47', 'replacement' => 'won 21', 'source_index' => 0, 'quote' => 'won 21'],
            ['field' => 'body', 'original' => '47 seats', 'replacement' => '21 seats', 'source_index' => 0, 'quote' => '21 seats'],
        ]]);
        $this->expectException(EditorSkipped::class);
        (new SourceEditor)->edit(new AiClient, ['body' => '<p>The party won 47 seats.</p>'], [['text' => 'The party won 21 seats.']]);
    }
}
