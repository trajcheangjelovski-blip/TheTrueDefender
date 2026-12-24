<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NativeCampaign extends Model
{
    protected $fillable = [
        'name', 'slug', 'is_enabled', 'floating_enabled', 'destination_url',
        'utm_source', 'utm_medium', 'utm_campaign', 'sponsor_label',
    ];

    protected $casts = ['is_enabled' => 'boolean', 'floating_enabled' => 'boolean'];

    public function creatives(): HasMany
    {
        return $this->hasMany(NativeCreative::class, 'campaign_id');
    }

    public function utmCampaign(): string
    {
        return $this->utm_campaign ?: $this->slug;
    }

    public function sponsorLabel(): string
    {
        return $this->sponsor_label ?: ('Sponsored by ' . $this->name);
    }

    public function getImpressionsAttribute(): int
    {
        return (int) $this->creatives()->sum('impressions');
    }

    public function getClicksAttribute(): int
    {
        return (int) $this->creatives()->sum('clicks');
    }
}
