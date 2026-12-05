<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class CommunityAnswer extends Model
{
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $table = 'community_answers';

    protected $fillable = [
        'community_post_id',
        'user_id',
        'parent_id',
        'body',
        'is_accepted',
        'votes_count',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_accepted' => 'boolean',
            'votes_count' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['body', 'is_accepted', 'status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(CommunityPost::class, 'community_post_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(CommunityAnswer::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(CommunityAnswer::class, 'parent_id');
    }

    public function votes(): MorphMany
    {
        return $this->morphMany(CommunityVote::class, 'votable');
    }
}