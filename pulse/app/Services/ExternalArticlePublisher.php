<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Models\User;
use App\Support\DailyCap;
use App\Support\Publisher;
use App\Support\PublishGate;
use Illuminate\Support\Str;

/**
 * Takes a FINISHED article from the external editorial worker (a Claude Code
 * agent that already did the scan → research → write → fact-check → SEO work on
 * another machine) and turns it into a Post on this site.
 *
 * The site keeps the last word: a story asked to publish still has to clear the
 * same PublishGate the in-house pipeline uses (verified, multi-source, long
 * enough, original, no AI tells/placeholders). Anything that fails is kept as a
 * draft and the reasons are returned so the worker can fix and resubmit. The
 * optional SEO floor (services.publish_api.min_seo, or a per-request override)
 * holds a thin-SEO article back the same way.
 *
 * @phpstan-type Result array{post: Post, published: bool, failures: array<string,string>, seo_score: int|null}
 */
class ExternalArticlePublisher
{
    public function __construct(
        private ImageService $images,
        private SeoBooster $booster,
        private SeoAnalyzer $seo,
    ) {}

    /**
     * @param  array<string,mixed>  $data  validated request payload
     * @return array{post: Post, published: bool, failures: array<string,string>, seo_score: int|null}
     */
    public function handle(array $data): array
    {
        $category = $this->resolveCategory((string) $data['category']);
        $wantsPublish = ($data['status'] ?? 'draft') === 'publish';

        $post = new Post;
        $post->fill([
            'title' => $data['title'],
            'body' => $data['body'],
            'excerpt' => $data['excerpt'] ?? null,
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'focus_keyword' => $data['focus_keyword'] ?? null,
            'takeaways' => $data['takeaways'] ?? null,
            'faqs' => $data['faqs'] ?? null,
            'source_name' => $data['source_name'] ?? null,
            'source_url' => $data['source_url'] ?? null,
            'story_type' => $data['story_type'] ?? null,
            'policy_version' => $data['policy_version'] ?? null,
        ]);

        $post->category_id = $category->id;
        $post->author_id = $this->defaultAuthorId();
        $post->status = 'draft';
        $post->is_breaking = (bool) ($data['is_breaking'] ?? false);

        // The worker fact-checked the story on its side; mark it so the news gate
        // treats it as verified. Caller must still send the sources that back it.
        $factChecked = (bool) ($data['fact_checked'] ?? false);
        $post->review_status = $data['review_status'] ?? ($factChecked ? 'ready' : null);
        if (isset($data['fact_check']) && is_array($data['fact_check'])) {
            $post->fact_check = $data['fact_check'];
        }

        // Sources: normalize to the shape PublishGate::distinctSourceCount reads
        // ({name, url, kind}); distinct hosts are what count toward the min.
        if (! empty($data['sources']) && is_array($data['sources'])) {
            $post->sources = $this->normalizeSources($data['sources']);
        }

        if (! empty($data['source_published_at'])) {
            $post->source_published_at = $data['source_published_at'];
        }

        // Featured image: prefer bytes the worker generated locally, else a URL.
        if (! empty($data['image_base64'])) {
            $post->featured_image = $this->images->storeFromBinary(
                base64_decode((string) $data['image_base64'], true) ?: null
            );
        } elseif (! empty($data['image_url'])) {
            $post->featured_image = $this->images->storeFromUrl((string) $data['image_url']);
        }

        $post->save();

        // SEO score: use the worker's number if given, else analyze locally
        // (the analyzer has a no-key rule-based fallback, so this never needs a
        // paid call). Recorded on the post and returned to the caller.
        $seoScore = $this->recordSeo($post, $data);

        if (! $wantsPublish) {
            return ['post' => $post, 'published' => false, 'failures' => [], 'seo_score' => $seoScore];
        }

        $minSources = $post->is_breaking ? BreakingPublisher::minSources() : null;
        $failures = PublishGate::failures($post, $minSources);

        $minSeo = (int) ($data['min_seo'] ?? Setting::get('publish_api_min_seo', config('services.publish_api.min_seo', 0)));
        if ($minSeo > 0 && $seoScore !== null && $seoScore < $minSeo) {
            $failures['low-seo'] = "SEO score {$seoScore} is below the required minimum of {$minSeo}.";
        }

        // Optional daily-cap backstop (off by default — the worker self-paces via
        // /api/plan; turn on `publish_api_respect_cap` to let the site enforce the
        // same daily cap / section reserves / pacing the in-house pipeline uses).
        if ((bool) Setting::get('publish_api_respect_cap', false)) {
            $failures += $this->capFailures($post);
        }

        if ($failures !== []) {
            // Held as a draft; the worker gets the reasons and can resubmit a fix.
            return ['post' => $post, 'published' => false, 'failures' => $failures, 'seo_score' => $seoScore];
        }

        Publisher::publish($post, $this->images, $this->booster);

        return ['post' => $post->fresh(), 'published' => true, 'failures' => [], 'seo_score' => $seoScore];
    }

    /**
     * The daily-cap / pacing reasons a story can't go live right now — the same
     * rules posts:promote-queued uses. Empty array = a slot is free.
     *
     * @return array<string,string>
     */
    private function capFailures(Post $post): array
    {
        $breaking = (bool) $post->is_breaking;

        if (PublishGate::isOpinion($post)) {
            return DailyCap::opinionRemaining() <= 0
                ? ['opinion-cap' => "Today's opinion slot is already used."]
                : [];
        }

        $slug = $post->category?->slug;

        if (DailyCap::remaining($breaking) <= 0) {
            return ['cap-reached' => 'Daily publish cap reached; held until the next day/window.'];
        }
        if (DailyCap::remainingFor($slug, $breaking) <= 0) {
            return ['section-full' => "This section's slots for today are used; held until the evening release."];
        }
        if (! DailyCap::paceAllows($breaking)) {
            return ['pacing' => 'Too soon for the next slot (pacing); try again shortly — see /api/plan next_slot.'];
        }

        return [];
    }

    private function resolveCategory(string $key): Category
    {
        $key = trim($key);

        return Category::query()
            ->where('slug', $key)
            ->orWhere('slug', Str::slug($key))
            ->orWhere('name', $key)
            ->firstOrFail();
    }

    private function defaultAuthorId(): ?int
    {
        $configured = Setting::get('default_author_id');
        if ($configured && User::whereKey($configured)->exists()) {
            return (int) $configured;
        }

        return User::query()->orderBy('id')->value('id');
    }

    /**
     * @param  array<int,mixed>  $sources
     * @return array<int,array<string,mixed>>
     */
    private function normalizeSources(array $sources): array
    {
        return collect($sources)
            ->map(function ($s) {
                if (is_string($s)) {
                    return ['name' => $s, 'url' => null, 'kind' => 'news'];
                }
                $s = (array) $s;

                return [
                    'name' => $s['name'] ?? $s['publisher'] ?? null,
                    'url' => $s['url'] ?? null,
                    'title' => $s['title'] ?? null,
                    'published_at' => $s['published_at'] ?? null,
                    'kind' => $s['kind'] ?? 'news',
                ];
            })
            ->filter(fn ($s) => filled($s['name']) || filled($s['url']))
            ->values()
            ->all();
    }

    /** @param array<string,mixed> $data */
    private function recordSeo(Post $post, array $data): ?int
    {
        if (isset($data['seo_score']) && is_numeric($data['seo_score'])) {
            $score = (int) $data['seo_score'];
        } else {
            try {
                $result = $this->seo->analyze(
                    $post->title,
                    $post->body,
                    $post->meta_title,
                    $post->meta_description,
                    $post->focus_keyword,
                    route('post.show', $post->slug),
                    filled($post->featured_image),
                );
                $score = isset($result['score']) ? (int) $result['score'] : null;
            } catch (\Throwable) {
                $score = null;
            }
        }

        if ($score !== null) {
            $post->forceFill([
                'seo_score' => $score,
                'seo_analyzed_at' => now(),
            ])->saveQuietly();
        }

        return $score;
    }
}
