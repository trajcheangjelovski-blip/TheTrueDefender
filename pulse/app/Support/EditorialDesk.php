<?php

namespace App\Support;

use App\Models\EditorialOverride;
use App\Models\Post;
use Illuminate\Support\Facades\Cache;

/**
 * An editor's manual decisions on a story, each recorded in editorial_overrides:
 *   approve    — write it even from one source / with a sensitive claim (still fact-checked)
 *   reject     — take it out of the queue for good
 *   retry      — send it back to the AI now
 *   prioritize — give it the viral score, so it goes next
 */
class EditorialDesk
{
    public const ACTIONS = ['approve', 'reject', 'retry', 'prioritize'];

    public static function apply(Post $post, string $action, ?int $userId = null, ?string $note = null): void
    {
        $from = $post->review_status;
        $package = (array) ($post->research_package ?? []);

        if (in_array($action, ['approve', 'retry'], true) && \App\Services\StorySynthesizer::exhaustedFactCheck($post)) {
            unset($package['fact_check_exhausted'], $package['hold_reason']);
            $post->forceFill(['research_package' => $package]);
        }

        switch ($action) {
            case 'approve':
                $package['verification'] = ['decision' => 'approved_manual', 'label' => SourcePolicy::LABELS['approved_manual'],
                    'reason' => 'An editor approved this story' . (filled($note) ? ": {$note}" : '.'), 'tier' => SourcePolicy::tier($post->source_url),
                    'independent' => PublishGate::distinctSourceCount($post), 'at' => now()->toIso8601String()];
                if (\App\Services\OpenAiEditor::isFinal($post)) {
                    unset($package['hold_reason']);
                    $package['openai_editor']['approved_at'] = now()->toIso8601String();
                    $post->forceFill(['research_package' => $package, 'review_status' => 'ready', 'queued_at' => now()]);
                    break;
                }
                // Written (or rewritten) by the AI next, then fact-checked as usual.
                $post->forceFill(['research_package' => $package, 'review_status' => null, 'web_researched_at' => null, 'queued_at' => now()]);
                self::resetRetries($post);
                break;
            case 'reject':
                $package['hold_reason'] = 'Rejected by an editor' . (filled($note) ? ": {$note}" : '.');
                $post->forceFill(['research_package' => $package, 'review_status' => 'rejected', 'queued_at' => null]);
                break;
            case 'retry':
                // An explicit human retry starts a new draft. Automatic jobs never clear this flag.
                if (\App\Services\OpenAiEditor::isFinal($post)) {
                    $package['openai_editor']['final_review'] = false;
                    $post->forceFill(['research_package' => $package]);
                }
                $post->forceFill(['review_status' => null, 'web_researched_at' => null, 'queued_at' => $post->queued_at ?? now()]);
                self::resetRetries($post);
                break;
            case 'prioritize':
                $post->forceFill(['editorial_score' => max((int) $post->editorial_score, SectionPace::viralScore()), 'queued_at' => $post->queued_at ?? now()]);
                break;
            default:
                throw new \InvalidArgumentException("Unknown editorial action: {$action}");
        }
        $post->save();

        EditorialOverride::create(['post_id' => $post->id, 'user_id' => $userId, 'action' => $action,
            'from_status' => $from, 'to_status' => $post->review_status, 'note' => $note]);
    }

    private static function resetRetries(Post $post): void
    {
        Cache::forget("re-research:{$post->id}");
        Cache::forget("reverify:{$post->id}");
        Cache::forget("story-crash:{$post->id}");
    }
}
