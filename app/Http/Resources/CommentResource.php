<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Comment */
class CommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user('sanctum');

        return [
            'id' => $this->id,
            'content' => $this->content,
            'parent_id' => $this->parent_id,
            'root_id' => $this->root_id,
            'depth' => $this->depth,
            'is_edited' => $this->edited_at !== null,
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => [
                'id' => $this->user?->id,
                'name' => $this->user?->name ?? 'Unknown',
                'avatar' => $this->user?->avatar,
            ],
            'reactions' => [
                'likes' => (int) ($this->likes_count ?? 0),
                'dislikes' => (int) ($this->dislikes_count ?? 0),
                'my_reaction' => $this->my_reaction ?? null, // 'like' | 'dislike' | null
            ],
            'permissions' => [
                'can_reply' => $this->depth < (int) config('commentables.max_depth', 3),
                'can_edit' => $viewer ? $viewer->can('update', $this->resource) : false,
                'can_delete' => $viewer ? $viewer->can('delete', $this->resource) : false,
            ],
            'replies' => $this->relationLoaded('replies')
                ? self::collection($this->replies)
                : [],
        ];
    }
}