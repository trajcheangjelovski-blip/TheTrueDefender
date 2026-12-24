<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NativeAdStat extends Model
{
    protected $fillable = ['creative_id', 'placement', 'impressions', 'clicks'];

    protected $casts = [
        'impressions' => 'integer',
        'clicks' => 'integer',
    ];

    public function creative(): BelongsTo
    {
        return $this->belongsTo(NativeCreative::class, 'creative_id');
    }

    public function ctr(): float
    {
        return $this->impressions > 0 ? round($this->clicks / $this->impressions * 100, 2) : 0.0;
    }
}
