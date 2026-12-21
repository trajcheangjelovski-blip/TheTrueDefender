<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ExternalArticlePublisher;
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
            'url' => $result['published'] ? url('/'.$post->slug) : null,
            'failures' => (object) $result['failures'],
        ], $result['published'] ? 201 : 202);
    }
}
