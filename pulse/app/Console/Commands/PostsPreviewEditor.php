<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\SourceEditor;
use Illuminate\Console\Command;
use UnexpectedValueException;

class PostsPreviewEditor extends Command
{
    protected $signature = 'posts:preview-editor {post : Article ID}';

    protected $description = 'Compare the stored draft with one paid source-backed edit, without saving or publishing.';

    public function handle(EditorialPipeline $pipeline, SourceEditor $editor): int
    {
        $post = Post::findOrFail($this->argument('post'));
        $draft = ['headline' => $post->title] + $post->only(['body', 'excerpt', 'social_text', 'meta_title', 'meta_description']);
        $ai = new AiClient(maxCalls: 1);
        try {
            $edited = $editor->edit($ai, $draft, $pipeline->recordedEvidence($post));
            foreach ($edited as $field => $value) {
                if ($value !== $draft[$field]) {
                    $this->output->writeln(strtoupper($field) . "\nBEFORE: " . $draft[$field] . "\nAFTER: " . $value, 1);
                }
            }
            if ($edited === $draft) {
                $this->info('Editor returned no changes.');
            }
        } catch (UnexpectedValueException $e) {
            $this->warn('Hold for review: ' . $e->getMessage());
            return self::FAILURE;
        } finally {
            $this->line('Usage: ' . json_encode($ai->usage()));
        }

        return self::SUCCESS;
    }
}
