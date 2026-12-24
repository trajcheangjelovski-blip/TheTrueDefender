<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class NativeCreative extends Model
{
    protected $fillable = [
        'campaign_id', 'label', 'headline', 'description', 'cta_label',
        'image_path', 'image_width', 'image_height', 'destination_url',
        'utm_content', 'is_enabled', 'weight', 'sort', 'impressions', 'clicks',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'weight' => 'integer',
        'sort' => 'integer',
        'image_width' => 'integer',
        'image_height' => 'integer',
        'impressions' => 'integer',
        'clicks' => 'integer',
    ];

    /**
     * Authorized TerraGuards product images shipped in public/ads/terraguards/,
     * with their intrinsic pixel dimensions (used to set width/height and stop
     * layout shift). Keyed by the public path stored in image_path.
     */
    public static function imageCatalog(): array
    {
        return [
            // Emotional / relatable (frames from the official promo video, captions cropped)
            'ads/terraguards/awake-314.jpg' => ['label' => 'Man awake at 3:14 AM (with clock)', 'w' => 1000, 'h' => 625],
            'ads/terraguards/awake-closeup.jpg' => ['label' => "Awake, can't sleep (close-up)", 'w' => 1000, 'h' => 625],
            'ads/terraguards/face-in-hands.jpg' => ['label' => 'Exhausted, face in hands', 'w' => 1000, 'h' => 625],
            'ads/terraguards/hands-to-face.jpg' => ['label' => 'Struggling to sleep (hands to face)', 'w' => 1000, 'h' => 625],
            'ads/terraguards/briefing-poster.jpg' => ['label' => 'Exhausted man, 3:14 AM (wide)', 'w' => 1920, 'h' => 1080],
            // Product / tech-focused
            'ads/terraguards/nightstand-top.webp' => ['label' => 'Device on nightstand (top)', 'w' => 1000, 'h' => 1000],
            'ads/terraguards/coil-closeup.webp' => ['label' => 'Copper coil close-up', 'w' => 1000, 'h' => 1000],
            'ads/terraguards/nightstand.webp' => ['label' => 'Device on nightstand', 'w' => 960, 'h' => 1200],
            'ads/terraguards/display-closeup.webp' => ['label' => 'Live frequency display', 'w' => 1000, 'h' => 1000],
            'ads/terraguards/desk-40hz.webp' => ['label' => 'Device on desk (40 Hz)', 'w' => 1200, 'h' => 900],
            'ads/terraguards/box-open.webp' => ['label' => 'Open box / what\'s included', 'w' => 1254, 'h' => 1254],
            'ads/terraguards/dual.webp' => ['label' => 'Two units (Complete Dual)', 'w' => 1200, 'h' => 900],
        ];
    }

    /** Select options (path => human label) for the Filament image picker. */
    public static function imageOptions(): array
    {
        return collect(static::imageCatalog())
            ->mapWithKeys(fn ($m, $path) => [$path => $m['label'] . '  (' . basename($path) . ')'])
            ->all();
    }

    protected static function booted(): void
    {
        // Keep intrinsic width/height in step with the chosen image so the
        // served <img> reserves the right space (no layout shift).
        static::saving(function (NativeCreative $c) {
            $meta = static::imageCatalog()[$c->image_path] ?? null;
            if ($meta) {
                $c->image_width = $meta['w'];
                $c->image_height = $meta['h'];
            }
        });
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NativeCampaign::class, 'campaign_id');
    }

    public function stats(): HasMany
    {
        return $this->hasMany(NativeAdStat::class, 'creative_id');
    }

    public function utmContent(): string
    {
        return $this->utm_content ?: Str::slug($this->label ?: $this->headline);
    }

    /**
     * Full destination URL with UTM parameters appended. The creative's own
     * destination_url wins over the campaign's; a placement is folded into
     * utm_content so the landing page can see where the click came from.
     */
    public function destinationUrl(?string $placement = null): string
    {
        $campaign = $this->campaign;
        $base = $this->destination_url ?: ($campaign?->destination_url ?? '');
        if ($base === '') {
            return '#';
        }

        // TerraGuards tracked short links (/go/<slug>) carry their own
        // attribution and 302-redirect, stripping any utm_* we add — so use
        // them verbatim. Our per-creative/placement tracking is separate.
        if (preg_match('#/go/[A-Za-z0-9/_.\-]+#', $base)) {
            return $base;
        }

        $content = $this->utmContent();
        if ($placement) {
            $content .= '__' . $placement;
        }

        $params = array_filter([
            'utm_source' => $campaign?->utm_source ?: 'thetruedefender',
            'utm_medium' => $campaign?->utm_medium ?: 'native',
            'utm_campaign' => $campaign?->utmCampaign() ?: 'terraguards',
            'utm_content' => $content,
        ]);

        $sep = str_contains($base, '?') ? '&' : '?';

        // Preserve any #fragment on the base URL (e.g. #watch) after the query.
        $frag = '';
        if (($hash = strpos($base, '#')) !== false) {
            $frag = substr($base, $hash);
            $base = substr($base, 0, $hash);
            $sep = str_contains($base, '?') ? '&' : '?';
        }

        return $base . $sep . http_build_query($params) . $frag;
    }

    public function ctr(): float
    {
        return $this->impressions > 0 ? round($this->clicks / $this->impressions * 100, 2) : 0.0;
    }
}
