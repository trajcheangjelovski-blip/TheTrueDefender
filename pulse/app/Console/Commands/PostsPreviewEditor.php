<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\EditorSkipped;
use App\Services\SourceEditor;
use App\Support\EditorBudget;
use Illuminate\Console\Command;
use UnexpectedValueException;

class PostsPreviewEditor extends Command
{
    protected $signature = 'posts:preview-editor {post : Article ID}';

    protected $description = 'Show what the OpenAI editor would correct in one article, without saving or publishing (one paid call, counted in the monthly limit).';

    public function handle(EditorialPipeline $pipeline, SourceEditor $editor): int
    {
        $post = Post::findOrFail($this->argument('post'));
        $draft = ['headline' => $post->title] + $post->only(['body', 'excerpt', 'social_text', 'meta_title', 'meta_description']);
        $ai = new AiClient(maxCalls: 1);
        $code = self::SUCCESS;
        try {
            $editor->edit($ai, $draft, $pipeline->recordedEvidence($post));
            foreach ($editor->report['edits'] ?? [] as $e) {
                $this->output->writeln(strtoupper($e['field']) . "\n  BEFORE: {$e['before']}\n  AFTER:  " . ($e['after'] === '' ? '(deleted)' : $e['after']) . "\n");
            }
            foreach ($editor->report['dropped'] ?? [] as $why) {
                $this->warn("Correction dropped: {$why}");
            }
            if (empty($editor->report['edits'])) {
                $this->info('No corrections.');
            }
        } catch (EditorSkipped $e) {
            $this->warn('Skipped (the article would publish with the local checks only): ' . $e->getMessage());
            $code = self::FAILURE;
        } catch (UnexpectedValueException $e) {
            $this->warn('Hold for review: ' . $e->getMessage());
            $code = self::FAILURE;
        } finally {
            $this->line(sprintf('Model %s · this call $%.4f · this month $%.2f of $%.2f',
                $editor->report['model'] ?? '?', $editor->report['usd'] ?? 0, EditorBudget::spent(), EditorBudget::limit()));
        }

        return $code;
    }
}
