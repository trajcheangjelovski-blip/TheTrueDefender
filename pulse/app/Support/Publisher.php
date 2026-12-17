<?php

namespace App\Support;

use App\Models\Post;
use App\Services\ImageService;
use App\Services\SeoBooster;

/**
 * Takes a draft live: featured image (generated now, so we only pay for images on
 * stories that actually publish), status/published_at, then search metadata.
 * Shared by posts:promote-queued and the breaking fast lane (BreakingPublisher).
 * Cap, pacing and PublishGate checks are the caller's job.
 */
class Publisher
{
    public static function publish(Post $post, ImageService $images, SeoBooster $booster): bool
    {
        // Scheduled promotion and the end of synthesis can both select the same draft.
        $lock = \Illuminate\Support\Facades\Cache::lock("publish-post:{$post->id}", 3600);
        if (! $lock->get()) {
            return false;
        }
        try {
            if (! Post::whereKey($post->id)->where('status', 'draft')
                ->where('updated_at', $post->getRawOriginal('updated_at'))->exists()) {
                return false;
            }
            if (! PublicationSeo::assess($post)) {
                self::holdForSeo($post);
                return false;
            }

            return self::publishDraft($post, $images, $booster);
        } finally {
            $lock->release();
        }
    }

    private static function holdForSeo(Post $post): void
    {
        $reason = PublicationSeo::reason($post);
        if ($post->isDirty(['seo_score', 'seo_analysis', 'meta_title', 'meta_description', 'focus_keyword'])) {
            $post->saveQuietly();
        }
        EditorialLog::onChange("seo-hold:{$post->id}", $reason, "Held #{$post->id} for {$reason}");
    }

    private static function publishDraft(Post $post, ImageService $images, SeoBooster $booster): bool
    {
        // AI-first image, matching the sources' ai_image preference; a blip just
        // leaves the category icon (posts:backfill-images heals it later).
        $imageId = $post->featured_image;
        if (blank($imageId)) {
            try {
                $imageId = $images->forPost($post);   // AI image, or the source photo on a local AI server
            } catch (\Throwable) {
                $imageId = null;
            }
        }

        $finalReview = \App\Services\OpenAiEditor::isFinal($post);
        // Headline and social post checked against the finished article before they go out (HeadlineGuard; 8 Dec,
        // #172 "performance reviews" for "performance improvement periods"). Never holds the story.
        if (blank($post->published_at)) {
            try {
                // A missing or broken social post ("Gov.", cut mid-sentence) is written again before it goes out.
                if (\App\Support\EditorialStandards::socialTextProblem($post->social_text) !== null) {
                    $post->social_text = null;
                    app(\App\Services\SocialCaptionService::class)->for($post);
                }
                if (! $finalReview) {
                    app(\App\Services\HeadlineGuard::class)->review($post, ['title', 'social_text']);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Headline check #{$post->id} failed: " . $e->getMessage());
            }
        }

        // The URL says what the published headline says. A draft keeps the slug of its first (ingest) title, which
        // the writer may have corrected since (8 Dec 2026: "...-drunk-flight-with-cocaine" for a pilot arrested before
        // boarding). Only at FIRST publication: a URL that has been public is never changed here.
        if (blank($post->published_at) && filled($post->title)) {
            $base = \Illuminate\Support\Str::limit(\Illuminate\Support\Str::slug($post->title), 120, '');
            $base = rtrim($base, '-') ?: 'story';
            if ($base !== '' && ! preg_match('/^' . preg_quote($base, '/') . '(-\d+)?$/', (string) $post->slug)) {
                $slug = $base;
                for ($i = 2; Post::where('slug', $slug)->whereKeyNot($post->id)->exists(); $i++) {
                    $slug = $base . '-' . $i;
                }
                $post->slug = $slug;
            }
        }

        // The legacy headline guard may have changed the final copy.
        if (! PublicationSeo::assess($post, false)) {
            self::holdForSeo($post);
            return false;
        }

        // A normal save fires PostObserver (social fan-out); web push is handled
        // separately by the throttled push:notify job.
        $post->forceFill([
            'featured_image' => $imageId,
            'status' => 'published',
            'published_at' => now(),
            'queued_at' => null,
        ])->save();

        // A fact-checked story published with wording a rule flags (PublishGate::SOFT_RULES): kept for an editor.
        if ($notes = PublishGate::wordingNotes($post)) {
            $package = (array) ($post->research_package ?? []);
            $package['wording_notes'] = ['at' => now()->toIso8601String(), 'rules' => $notes];
            $post->forceFill(['research_package' => $package])->saveQuietly();
            EditorialLog::write("Published #{$post->id} with wording for an editor to polish (" . implode(', ', array_keys($notes)) . ") — {$post->title}");
        }

        return true;
    }
}
