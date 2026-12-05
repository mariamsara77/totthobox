<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

class AiContentReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'layers'         => 'array',
            'previous_state' => 'array',
            'is_whitelisted' => 'boolean',
            'scanned_at'     => 'datetime',
            'actioned_at'    => 'datetime',
            'approved_at'    => 'datetime',
        ];
    }

    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    public function modelClass(): string
    {
        return Relation::getMorphedModel($this->reportable_type) ?? $this->reportable_type;
    }

    public function shortType(): string
    {
        return class_basename($this->modelClass());
    }

    public function typeLabel(): string
    {
        return config('ai_detection.models.' . $this->modelClass() . '.label') ?? $this->shortType();
    }
}