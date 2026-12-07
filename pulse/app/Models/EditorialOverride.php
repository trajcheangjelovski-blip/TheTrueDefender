<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One editor's manual decision on a story (App\Support\EditorialDesk), kept as an audit log. */
class EditorialOverride extends Model
{
    protected $fillable = ['post_id', 'user_id', 'action', 'from_status', 'to_status', 'note'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
