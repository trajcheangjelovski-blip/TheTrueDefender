<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The short AI caption used for social posts (posted before the link). Ingested
 * posts already get one from the rewrite; this fills it in on demand for manual
 * or older posts, caching the result on the post so it's generated only once.
 */
class SocialCaptionService
{
    public function for(Post $post): string
    {
        if (filled($post->social_text)) {
            return $post->social_text;
        }

        // Never cut a sentence (10 Dec 2026: posts went out as "Gov." and cut mid-word): whole sentences of the
        // summary that fit, otherwise the headline.
        $caption = OpenAiEditor::isFinal($post) ? null : $this->generate($post);
        if (\App\Support\EditorialStandards::socialTextProblem($caption) !== null) {
            $caption = \App\Support\EditorialStandards::sentencesWithin((string) $post->excerpt, 180) ?: Str::limit(strip_tags((string) $post->title), 180, '');
        }

        // Cache it on the post so we don't regenerate on every channel/retry.
        $post->forceFill(['social_text' => $caption])->saveQuietly();

        return $caption;
    }

    private function generate(Post $post): ?string
    {
        $key = \App\Support\AiEndpoint::key();
        if (blank($key)) {
            return null;
        }

        try {
            \App\Support\AiEndpoint::timeLimit(60);
            $response = Http::withToken(trim($key))
                ->timeout(30)
                ->retry(2, 1000, \App\Support\OpenAiRetry::when(), throw: false)
                ->acceptJson()
                ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                    'model' => Setting::get('openai_model', config('services.openai.model')),
                    'messages' => [
                        ['role' => 'system', 'content' =>
                            'Write ONE social-media post (one or two complete sentences, max 180 characters) that states '
                            . 'this news accurately in a natural voice. No clickbait, no question, no curiosity gap, no hashtags, '
                            . 'no URL, no quotation marks. No emoji on stories about deaths, injuries, crime, abuse or minors; '
                            . 'otherwise at most one. State only what the headline and summary state, and keep their qualifiers '
                            . '("reportedly", "alleged", "proposed"). ' . \App\Services\HeadlineGuard::TERM_RULE
                            . ' Return only the caption text.'],
                        ['role' => 'user', 'content' =>
                            'HEADLINE: ' . $post->title . "\n\n" . Str::limit(strip_tags($post->excerpt ?? ''), 400, '')],
                    ],
                ])->throw();

            $text = trim((string) data_get($response->json(), 'choices.0.message.content', ''));
            $text = trim($text, " \t\n\r\0\x0B\"'");

            return $text !== '' ? Str::limit($text, 280, '') : null;
        } catch (\Throwable $e) {
            Log::warning('Social caption generation failed: ' . $e->getMessage());

            return null;
        }
    }
}
