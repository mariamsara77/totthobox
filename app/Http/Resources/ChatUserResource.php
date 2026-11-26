<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'avatar' => $this->relationLoaded('media')
                ? ($this->getFirstMediaUrl('avatars', 'thumb') ?: null)
                : ($this->avatar ?: null),
            'avatar_url' => $this->avatar_url,
            'is_online' => $this->isOnline(),
            'last_active_at' => $this->last_active_at?->toISOString(),
            'last_seen' => $this->last_active_at
                ? $this->last_active_at->diffForHumans()
                : 'long ago',
            'sent_messages' => $this->whenLoaded('sentMessages'),
            'received_messages' => $this->whenLoaded('receivedMessages'),
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')),
        ];
    }
}
