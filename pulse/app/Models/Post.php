<?php

namespace App\Models;

use App\Observers\PostObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[ObservedBy([PostObserver::class])]
class Post extends Model
{
    protected $fillable = [
        'title', 'slug', 'excerpt', 'body', 'takeaways', 'faqs', 'category_id', 'author_id',
        'featured_image', 'image_icon', 'status', 'is_featured', 'published_at',
        'views', 'impressions', 'clicks', 'source_name', 'source_url', 'push_notified_at', 'social_posted_at', 'social_text',
        'meta_title', 'meta_description', 'focus_keyword',
        'seo_score', 'seo_analysis', 'seo_analyzed_at',
        'gsc_position', 'gsc_clicks', 'gsc_impressions', 'gsc_ctr', 'gsc_synced_at',
        'is_breaking', 'breaking_until', 'is_trending', 'trending_until', 'is_developing',
        'allow_comments', 'fix_attempts', 'editorial_score', 'queued_at', 'sources', 'web_researched_at',
        'policy_version', 'story_type', 'review_status', 'fact_check', 'ai_usage', 'source_published_at', 'coverage_outlets',
        'research_package', 'event_key', 'event_date', 'content_updated_at',
    ];

    protected $casts = [
        'is_featured' => 'boolean',
        'takeaways' => 'array',
        'faqs' => 'array',
        'allow_comments' => 'boolean',
        'is_breaking' => 'boolean',
        'breaking_until' => 'datetime',
        'is_trending' => 'boolean',
        'trending_until' => 'datetime',
        'is_developing' => 'boolean',
        'published_at' => 'datetime',
        'content_updated_at' => 'datetime',
        'push_notified_at' => 'datetime',
        'social_posted_at' => 'datetime',
        'views' => 'integer',
        'seo_analysis' => 'array',
        'seo_analyzed_at' => 'datetime',
        'gsc_position' => 'float',
        'gsc_ctr' => 'float',
        'gsc_synced_at' => 'datetime',
        'editorial_score' => 'integer',
        'queued_at' => 'datetime',
        'sources' => 'array',
        'web_researched_at' => 'datetime',
        'fact_check' => 'array',
        'ai_usage' => 'array',
        'source_published_at' => 'datetime',
        'coverage_outlets' => 'array',
        'research_package' => 'array',
        'event_date' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(function (Post $post) {
            if (blank($post->slug)) {
                $post->slug = Str::slug($post->title);
            }
            if ($post->status === 'published' && blank($post->published_at)) {
                $post->published_at = now();
            }
        });
    }

    /**
     * Cover manual publication and quiet AI updates as well as PublishGate. Runs
     * for save(), saveQuietly(), create() and every queued/retried writer, so the
     * switched-off sections (App\Support\ArticleSections) can't be stored live.
     */
    public function save(array $options = [])
    {
        $sections = \App\Support\ArticleSections::class;
        $opinion = \App\Support\PublishGate::isOpinion($this);

        if (! $sections::takeawaysEnabled() && ! empty($this->takeaways)) {
            $this->takeaways = null;
        }
        if ($this->isDirty('body')) {
            $this->body = $sections::strip($this->body, $opinion);
        }

        // Readers see "Updated <date>" when a live article's text changes after publication.
        if ($this->exists && $this->getOriginal('status') === 'published' && $this->status === 'published'
            && $this->published_at && $this->published_at->lt(now()->subMinutes(30))
            && ($this->isDirty('body') || $this->isDirty('title')) && ! $this->isDirty('content_updated_at')) {
            $this->content_updated_at = now();
        }

        if ($this->status === 'published' && ($this->isDirty('body') || $this->isDirty('status'))) {
            if (! $sections::sourcesEnabled() && \App\Support\PublicSourceSections::hasSection($this->body)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'body' => \App\Support\PublicSourceSections::MESSAGE,
                ]);
            }
            if ($found = $sections::found($this->body, $opinion)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['body' => $sections::message($found)]);
            }
        }

        return parent::save($options);
    }

    /**
     * Always store the source's publish time in UTC. A Carbon carrying the outlet's
     * own offset (e.g. "05:20 -04:00") would otherwise be saved as "05:20" — the
     * datetime cast formats without converting — making the story look 4h older.
     */
    public function setSourcePublishedAtAttribute($value): void
    {
        $this->attributes['source_published_at'] = blank($value)
            ? null
            : $this->fromDateTime(\Illuminate\Support\Carbon::parse($value)->utc());
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('published_at', '<=', now());
    }

    /** Posts currently flagged breaking (not yet expired). */
    public function scopeBreakingActive(Builder $query): Builder
    {
        return $query->where('is_breaking', true)
            ->where(fn (Builder $q) => $q->whereNull('breaking_until')->orWhere('breaking_until', '>=', now()));
    }

    /** Is this post's breaking flag currently live? */
    public function getIsBreakingNowAttribute(): bool
    {
        return $this->is_breaking
            && ($this->breaking_until === null || $this->breaking_until->isFuture());
    }

    /** Posts currently pinned as trending (not yet expired). */
    public function scopeTrendingActive(Builder $query): Builder
    {
        return $query->where('is_trending', true)
            ->where(fn (Builder $q) => $q->whereNull('trending_until')->orWhere('trending_until', '>=', now()));
    }

    public function getIsTrendingNowAttribute(): bool
    {
        return $this->is_trending
            && ($this->trending_until === null || $this->trending_until->isFuture());
    }

    /** Rewritten drafts of this article awaiting (or past) editorial approval. */
    public function revisions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PostRevision::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function tags(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * Attach topic tags from a list of names (AI-suggested or hand-entered),
     * creating any that don't exist yet. Caps at 6 so pages stay focused.
     *
     * @param  array<int,string>  $names
     */
    public function syncTagsFromNames(array $names): void
    {
        $ids = Tag::idsForNames(array_slice(array_values($names), 0, 6));
        $this->tags()->sync($ids);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function comments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** The latest approved comment — used as a teaser on "Most Discussed". */
    public function topApprovedComment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Comment::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->where('status', 'approved'),
        );
    }

    /** Approved TOP-LEVEL comments, oldest first (replies load separately). */
    public function approvedComments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->comments()->approved()->whereNull('parent_id')->oldest();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** Human "x hours ago" for the front-end meta rows. */
    public function getTimeAgoAttribute(): string
    {
        return optional($this->published_at)->diffForHumans() ?? '';
    }

    /**
     * Public URL of the featured image at the right size for its placement
     * (hero 1600x900 | card 800x450 | thumb 400x225). Falls back to the
     * original file when the variant doesn't exist; null when no image.
     */
    public function imageUrl(?string $size = null): ?string
    {
        if (blank($this->featured_image)) {
            return null;
        }

        if ($size !== null) {
            $variant = preg_replace('/\.[^.]+$/', '', $this->featured_image) . "-{$size}.jpg";
            if (file_exists(storage_path('app/public/' . $variant))) {
                return asset('storage/' . $variant);
            }
        }

        return asset('storage/' . $this->featured_image);
    }

    /**
     * The watermarked SHARE image (brand baked in) for social og:image, so the
     * logo travels with reshares/downloads. Falls back to the clean hero/original
     * if the share variant hasn't been generated yet.
     */
    public function shareImageUrl(): ?string
    {
        if (blank($this->featured_image)) {
            return null;
        }
        $variant = preg_replace('/\.[^.]+$/', '', $this->featured_image) . '-share.jpg';
        if (file_exists(storage_path('app/public/' . $variant))) {
            return asset('storage/' . $variant);
        }

        return $this->imageUrl('hero') ?? asset('storage/' . $this->featured_image);
    }

    /**
     * Responsive srcset built from the existing size-variants, so the browser
     * downloads the right size (mobile gets thumb/card, not the full hero).
     */
    public function imageSrcset(): ?string
    {
        if (blank($this->featured_image)) {
            return null;
        }

        $stem = preg_replace('/\.[^.]+$/', '', $this->featured_image);
        $parts = [];
        foreach (['thumb' => 400, 'card' => 800, 'hero' => 1600] as $name => $w) {
            $variant = "{$stem}-{$name}.jpg";
            if (file_exists(storage_path('app/public/' . $variant))) {
                $parts[] = asset('storage/' . $variant) . " {$w}w";
            }
        }

        return $parts ? implode(', ', $parts) : null;
    }

    /**
     * The public, named author of this post when one is assigned and flagged as
     * a public author — otherwise null (the post falls back to the brand byline).
     * Centralizing this keeps the byline, author page and JSON-LD consistent.
     */
    public function publicAuthorUser(): ?User
    {
        $author = $this->author; // belongsTo(User, author_id)

        return $author && $author->isPublicAuthor() ? $author : null;
    }

    /**
     * Public byline text. A real named author wins (E-E-A-T); otherwise we fall
     * back to the configured brand name so legacy posts still render.
     */
    public function getPublicAuthorAttribute(): string
    {
        return $this->publicAuthorUser()?->name
            ?? \App\Models\Setting::get('public_author', config('app.name', 'TheTrueDefender'));
    }

    /** Where the byline links: the author's page if named, else editorial standards. */
    public function getPublicAuthorUrlAttribute(): string
    {
        return $this->publicAuthorUser()?->authorUrl()
            ?? route('page', 'editorial-standards');
    }

    /** True when the byline is a real person (drives Person vs Organization schema). */
    public function getPublicAuthorIsPersonAttribute(): bool
    {
        return $this->publicAuthorUser() !== null;
    }

    /** Role/title shown next to the byline (e.g. "Editor-in-Chief"), or null. */
    public function getPublicAuthorTitleAttribute(): ?string
    {
        return $this->publicAuthorUser()?->title;
    }

    /** Initials shown in the avatar — the author's, or the brand's "TTD". */
    public function getPublicAuthorInitialsAttribute(): string
    {
        if ($name = $this->publicAuthorUser()?->name) {
            $parts = preg_split('/\s+/', trim($name)) ?: [];
            $first = mb_substr($parts[0] ?? '', 0, 1);
            $last = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';

            return mb_strtoupper($first . $last) ?: 'TTD';
        }

        return 'TTD';
    }

    /** Estimated reading time in minutes (~200 wpm). */
    public function getReadingMinutesAttribute(): int
    {
        $words = str_word_count(strip_tags($this->body ?? ''));

        return max(1, (int) ceil($words / 200));
    }

    /**
     * Split the body at a paragraph boundary near the middle, so an
     * in-article ad can sit between the halves. Returns [first, second|null].
     */
    public function bodyParts(): array
    {
        // Render-time safety net for rows written outside the model (imports,
        // restored backups): switched-off sections never reach the page.
        $body = \App\Support\ArticleSections::strip((string) ($this->body ?? ''), \App\Support\PublishGate::isOpinion($this));
        $paragraphs = array_values(array_filter(
            preg_split('/<\/p>/i', $body),
            fn ($p) => trim($p) !== '',
        ));

        if (count($paragraphs) < 2) {
            return [$body, null];
        }

        $mid = (int) ceil(count($paragraphs) / 2);
        $first = implode('</p>', array_slice($paragraphs, 0, $mid)) . '</p>';
        $second = implode('</p>', array_slice($paragraphs, $mid)) . '</p>';

        return [$first, $second];
    }
}
