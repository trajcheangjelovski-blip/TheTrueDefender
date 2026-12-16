<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One OpenAI editor review of an article attempt (internal; shown only in the admin monitor). */
class EditorReview extends Model
{
    protected $table = 'openai_editor_reviews';

    protected $guarded = [];

    protected $casts = [
        'priority' => 'boolean',
        'priority_reasons' => 'array',
        'original' => 'array',
        'corrected' => 'array',
        'edits' => 'array',
        'dropped' => 'array',
        'concerns' => 'array',
        'search_requests' => 'array',
        'sources' => 'array',
        'usd' => 'float',
    ];

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
