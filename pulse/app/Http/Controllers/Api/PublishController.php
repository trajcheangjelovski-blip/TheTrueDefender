<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\IngestSource;
use App\Models\Post;
use App\Models\Setting;
use App\Services\ExternalArticlePublisher;
use App\Support\DailyCap;
use App\Support\QuizAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * External editorial worker → site publish bridge. Protected by the
 * `publish.token` middleware (bearer token). See EDITORIAL_SYSTEM.md / the
 * publish-API section for the full contract.
 */
class PublishController extends Controller
{
    /** Liveness + auth probe: the worker calls this to confirm its token works. */
    public function health(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'service' => 'thetruedefender-publish-api',
            'time' => now()->toIso8601String(),
        ]);
    }

    /** Create an article from a finished payload and publish it if it clears the gate. */
    public function publish(Request $request, ExternalArticlePublisher $publisher): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'category' => ['required', 'string', 'max:120'],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'focus_keyword' => ['nullable', 'string', 'max:120'],
            'takeaways' => ['nullable', 'array'],
            'takeaways.*' => ['string', 'max:500'],
            'faqs' => ['nullable', 'array'],
            'source_name' => ['nullable', 'string', 'max:160'],
            'source_url' => ['nullable', 'url', 'max:2048'],
            'source_published_at' => ['nullable', 'date'],
            'story_type' => ['nullable', 'string', 'max:40'],
            'policy_version' => ['nullable', 'string', 'max:40'],
            'is_breaking' => ['nullable', 'boolean'],
            'fact_checked' => ['nullable', 'boolean'],
            'fact_check' => ['nullable', 'array'],
            'review_status' => ['nullable', 'string', 'max:30'],
            'sources' => ['nullable', 'array'],
            'seo_score' => ['nullable', 'integer', 'between:0,100'],
            'min_seo' => ['nullable', 'integer', 'between:0,100'],
            'image_url' => ['nullable', 'url', 'max:2048'],
            'image_base64' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,publish'],
        ]);

        $result = $publisher->handle($data);
        $post = $result['post'];

        return response()->json([
            'id' => $post->id,
            'slug' => $post->slug,
            'status' => $post->status,
            'published' => $result['published'],
            'seo_score' => $result['seo_score'],
            'url' => $result['published'] ? route('post.show', $post->slug) : null,
            'failures' => (object) $result['failures'],
        ], $result['published'] ? 201 : 202);
    }

    /** Today's publishing plan, so the worker self-paces (what section, publish now?). */
    public function plan(): JsonResponse
    {
        $slots = DailyCap::sectionSlots();
        $open = DailyCap::unfilledSlots();
        $sections = [];
        foreach ($slots as $slug => $n) {
            $sections[$slug] = [
                'slots' => $n,
                'open' => $open[$slug] ?? 0,
                'remaining' => DailyCap::remainingFor($slug, false),
            ];
        }

        return response()->json([
            'cap' => DailyCap::cap(),
            'published_today' => DailyCap::publishedToday(),
            'remaining' => DailyCap::remaining(),
            'remaining_breaking' => DailyCap::remaining(true),
            'pace_allows' => DailyCap::paceAllows(),
            'next_slot' => DailyCap::nextSlotLabel(),
            'opinion_remaining' => DailyCap::opinionRemaining(),
            'reserves_released' => DailyCap::released(),
            'sections' => $sections,
        ]);
    }

    /** Recently published stories — the worker uses these to avoid re-covering an event. */
    public function recent(Request $request): JsonResponse
    {
        $limit = min(100, max(1, (int) $request->query('limit', 50)));
        $cats = Category::pluck('slug', 'id');

        $posts = Post::published()
            ->latest('published_at')
            ->limit($limit)
            ->get(['id', 'title', 'slug', 'source_url', 'event_key', 'category_id', 'published_at']);

        return response()->json([
            'posts' => $posts->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->title,
                'slug' => $p->slug,
                'source_url' => $p->source_url,
                'event_key' => $p->event_key,
                'category' => $cats[$p->category_id] ?? null,
                'published_at' => optional($p->published_at)->toIso8601String(),
            ])->all(),
        ]);
    }

    /** The active news feeds configured in the admin — the worker's source list. */
    public function sources(): JsonResponse
    {
        $cats = Category::pluck('slug', 'id');

        $feeds = IngestSource::where('is_active', true)
            ->get(['id', 'name', 'feed_url', 'category_id', 'auto_publish', 'ai_image', 'max_items']);

        return response()->json([
            'sources' => $feeds->map(fn ($s) => [
                'name' => $s->name,
                'feed_url' => $s->feed_url,
                'category' => $cats[$s->category_id] ?? null,
                'ai_image' => (bool) $s->ai_image,
                'max_items' => $s->max_items,
            ])->all(),
        ]);
    }

    /** Recent stories a daily quiz can be built from (+ whether one already exists today). */
    public function quizStories(): JsonResponse
    {
        $posts = QuizAvailability::eligiblePosts();

        return response()->json([
            'exists_today' => QuizAvailability::available(),
            'min_stories' => QuizAvailability::MIN_STORIES,
            'window_days' => QuizAvailability::WINDOW_DAYS,
            'stories' => $posts->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->title,
                'excerpt' => strip_tags((string) $p->excerpt),
            ])->values()->all(),
        ]);
    }

    /** Store today's quiz (5 questions the worker wrote from the eligible stories). */
    public function quizStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'questions' => ['required', 'array', 'size:5'],
            'questions.*.question' => ['required', 'string', 'max:300'],
            'questions.*.options' => ['required', 'array', 'size:4'],
            'questions.*.options.*' => ['required', 'string', 'max:200'],
            'questions.*.answer' => ['required', 'integer', 'between:0,3'],
            'questions.*.explain' => ['required', 'string', 'max:400'],
            'post_ids' => ['nullable', 'array'],
            'post_ids.*' => ['integer'],
        ]);

        $postIds = $data['post_ids'] ?? QuizAvailability::eligiblePosts()->pluck('id')->all();
        $validIds = Post::published()->whereIn('id', $postIds)->pluck('id')->all();

        if (count($validIds) < QuizAvailability::MIN_STORIES) {
            return response()->json([
                'error' => 'Not enough valid recent published stories to support a quiz.',
                'have' => count($validIds),
                'need' => QuizAvailability::MIN_STORIES,
            ], 422);
        }

        Setting::put('daily_quiz', json_encode([
            'version' => QuizAvailability::VERSION,
            'date' => QuizAvailability::today(),
            'generated_at' => now()->toIso8601String(),
            'post_ids' => $validIds,
            'questions' => array_values($data['questions']),
        ]));

        return response()->json([
            'ok' => true,
            'date' => QuizAvailability::today(),
            'questions' => count($data['questions']),
        ], 201);
    }
}
