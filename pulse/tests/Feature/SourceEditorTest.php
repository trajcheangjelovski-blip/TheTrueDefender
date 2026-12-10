<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AiClient;
use App\Services\SourceEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UnexpectedValueException;

class SourceEditorTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_uses_its_own_endpoint_and_accounts_for_one_call(): void
    {
        Setting::put('ai_base_url', 'http://ollama.test/v1');
        config(['services.openai.editor_key' => 'test-editor-only']);
        $edit = ['field' => 'body', 'original' => '47 seats', 'replacement' => '21 seats',
            'source_index' => 0, 'quote' => 'The party won 21 seats.'];
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
            'model' => 'gpt-5.4-mini', 'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 80],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['hold_reason' => '', 'edits' => [$edit]])]]],
        ])]);
        $ai = new AiClient;
        $edited = (new SourceEditor)->edit($ai, ['body' => '<p>The party won 47 seats.</p>'],
            [['text' => 'The party won 21 seats.', 'url' => 'https://example.org/results']]);
        $this->assertSame('<p>The party won 21 seats.</p>', $edited['body']);
        $this->assertSame(1, $ai->usage()['by_stage']['openai_source_editor']['calls']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer test-editor-only') && $request['max_completion_tokens'] === 2200);
        Http::assertSentCount(1);
    }

    public function test_an_outage_holds_the_draft_after_one_attempt(): void
    {
        config(['services.openai.editor_key' => 'test-editor-only']);
        Http::fake(['*' => Http::response([], 503)]);
        try {
            (new SourceEditor)->edit(new AiClient, ['body' => '<p>A draft.</p>'], [['text' => 'A report.']]);
            $this->fail('An outage must hold the draft.');
        } catch (UnexpectedValueException $e) {
            $this->assertSame('No complete editorial decision received.', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_an_unsourced_replacement_cannot_change_the_article(): void
    {
        $this->expectException(UnexpectedValueException::class);
        SourceEditor::apply(['body' => '<p>Curry had an irregular heartbeat.</p>'], [
            ['field' => 'body', 'original' => 'an irregular heartbeat', 'replacement' => 'cardiomyopathy',
                'source_index' => 0, 'quote' => 'confirmed diagnosis'],
        ], [['text' => 'An irregular heartbeat prompted further tests.']]);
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
        $this->expectException(UnexpectedValueException::class);
        SourceEditor::apply(['body' => '<p><a href="/url">report</a></p>'], [
            ['field' => 'body', 'original' => '/url', 'replacement' => '', 'source_index' => -1, 'quote' => ''],
        ], []);
    }
}
