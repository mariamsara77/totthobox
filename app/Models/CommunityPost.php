<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class CommunityPost extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;
    use LogsActivity;
    use SoftDeletes;

    protected $table = 'community_posts';

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'slug',
        'body',
        'excerpt',
        'category_slug',
        'tags',
        'status',
        'is_featured',
        'is_solved',
        'accepted_answer_id',
        'views_count',
        'votes_count',
        'comments_count',
        'reading_time_minutes',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'is_featured' => 'boolean',
            'is_solved' => 'boolean',
            'views_count' => 'integer',
            'votes_count' => 'integer',
            'comments_count' => 'integer',
            'reading_time_minutes' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CommunityPost $post): void {
            if (empty($post->slug)) {
                $baseSlug = Str::slug($post->title) ?: 'post';

                $post->slug = $baseSlug . '-' . Str::lower(Str::random(6));
            }

            if (is_null($post->reading_time_minutes)) {
                $post->reading_time_minutes = self::estimateReadingTime(
                    $post->body
                );
            }
        });
    }

    /**
     * Calculate reading time for both Bengali and English content.
     */
    public static function estimateReadingTime(?string $body): int
    {
        $text = html_entity_decode(
            $body ?? '',
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $text = strip_tags($text);

        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $matches);

        $wordCount = count($matches[0] ?? []);

        return max(1, (int) ceil($wordCount / 200));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'type',
                'title',
                'status',
                'is_featured',
                'is_solved',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('community_images');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(
            CommunityAnswer::class,
            'community_post_id'
        );
    }

    public function acceptedAnswer(): BelongsTo
    {
        return $this->belongsTo(
            CommunityAnswer::class,
            'accepted_answer_id'
        );
    }

    public function votes(): MorphMany
    {
        return $this->morphMany(CommunityVote::class, 'votable');
    }

    /**
     * Only publicly available posts.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', 'published')
            ->where(function (Builder $q): void {
                $q->whereNull('published_at')
                    ->orWhere('published_at', '<=', now());
            });
    }

    /**
     * Filter posts by type.
     */
    public function scopeOfType(
        Builder $query,
        ?string $type
    ): Builder {
        if (in_array($type, ['question', 'article'], true)) {
            $query->where('type', $type);
        }

        return $query;
    }

    /**
     * Full-text search on title and body.
     */
    public function scopeSearchFullText(
        Builder $query,
        ?string $term
    ): Builder {
        $clean = trim((string) $term);

        if ($clean === '') {
            return $query;
        }

        return $query->whereFullText(
            ['title', 'body'],
            $clean
        );
    }
}