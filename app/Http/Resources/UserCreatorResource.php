<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserCreatorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'slug'           => $this->slug,
            'avatar_url'     => $this->avatar_url ?? null,
            'profession'     => $this->profession,
            'is_verified'    => (bool) $this->email_verified_at,
            'is_online'      => method_exists($this->resource, 'isOnline') ? $this->isOnline() : false,
            'last_active_at' => $this->last_active_at?->diffForHumans(),
        ];
    }
}