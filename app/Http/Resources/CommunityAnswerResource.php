<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CommunityAnswerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'community_post_id' => $this->community_post_id,
            'parent_id' => $this->parent_id,
            'body' => $this->body,
            'is_accepted' => $this->is_accepted,
            'votes_count' => $this->votes_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'author' => $this->whenLoaded('author', fn() => [
                'id' => $this->author->id,
                'name' => $this->author->name,
            ]),
            'replies' => CommunityAnswerResource::collection($this->whenLoaded('replies')),
        ];
    }
}