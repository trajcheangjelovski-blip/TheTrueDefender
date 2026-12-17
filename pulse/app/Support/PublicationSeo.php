<?php

namespace App\Support;

use App\Models\Post;
use App\Services\ReviewQuality;
use App\Services\SeoAnalyzer;
use Illuminate\Validation\ValidationException;

final class PublicationSeo
{
    public const MINIMUM = 80;
    public const TARGET = 90;

    public static function passes(?int $score): bool
    {
        return $score !== null && $score >= self::MINIMUM && $score <= 100;
    }

    /** Only the current on-page checklist counts. No network, model or cached grade. */
    public static function assess(Post $post, bool $prepare = true): bool
    {
        if ($prepare) {
            $post->meta_title = ReviewQuality::title(trim((string) $post->meta_title) ?: (string) $post->title);
            $post->meta_description = ReviewQuality::description([
                'headline' => $post->title, 'body' => $post->body, 'excerpt' => $post->excerpt,
                'meta_description' => $post->meta_description,
            ]);
            $post->focus_keyword = ReviewQuality::keyword($post);
        }
        $analysis = app(SeoAnalyzer::class)->reviewedScore($post);
        $post->forceFill(['seo_score' => $analysis['score'], 'seo_analysis' => $analysis, 'seo_analyzed_at' => now()]);

        return self::passes($post->seo_score);
    }

    public static function reason(Post $post): string
    {
        $score = $post->seo_score ?? 'missing';
        $fixes = array_slice((array) ($post->seo_analysis['suggestions'] ?? []), 0, 4);

        return "SEO {$score}/100. Minimum 80, target 90. " . implode(' ', $fixes);
    }

    public static function manual(Post $post, array $data): array
    {
        if (($data['status'] ?? '') !== 'published' || $post->status === 'published') {
            return $data;
        }
        $draft = clone $post;
        $draft->fill($data);
        if (! self::assess($draft, false)) {
            throw ValidationException::withMessages(['data.status' => self::reason($draft)]);
        }

        return array_replace($data, $draft->only(['seo_score', 'seo_analysis', 'seo_analyzed_at']));
    }
}
