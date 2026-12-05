<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CommunityPostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /*
         * Detect the current controller action.
         * No route names are required.
         */
        $action = $request->route()?->getActionMethod();

        /*
         * Include body in:
         * - Post details
         * - Post creation response
         * - Post update response
         * - Explicit include_body=1 requests
         */
        $includeBody = in_array($action, [
            'show',
            'store',
            'update',
        ], true) || $request->boolean('include_body');

        return [
            'id' => $this->id,

            'type' => $this->type,

            'title' => $this->title,

            'slug' => $this->slug,

            'excerpt' => $this->excerpt,

            'body' => $this->when(
                $includeBody,
                fn() => $this->body
            ),

            'category_slug' => $this->category_slug,

            'tags' => $this->tags ?? [],

            'status' => $this->status,

            'is_featured' => $this->is_featured,

            'is_solved' => $this->is_solved,

            'accepted_answer_id' => $this->accepted_answer_id,

            'views_count' => $this->views_count,

            'votes_count' => $this->votes_count,

            'comments_count' => $this->comments_count,

            'reading_time_minutes' => $this->reading_time_minutes,

            'published_at' => $this->published_at?->toIso8601String(),

            'created_at' => $this->created_at?->toIso8601String(),

            'updated_at' => $this->updated_at?->toIso8601String(),

            /*
 * Only present when withCount() is used (My Posts dashboard).
 */
            'upvotes_count' => $this->whenHas('upvotes_count', fn() => (int) $this->upvotes_count),

            'downvotes_count' => $this->whenHas('downvotes_count', fn() => (int) $this->downvotes_count),

            /*
             * Only return images when media relationship is loaded.
             */
            'images' => $this->whenLoaded(
                'media',
                fn() => $this->getMedia('community_images')
                    ->map(fn($media) => [
                        'id' => $media->id,
                        'url' => $media->getUrl(),
                    ])
                    ->values()
            ),

            /*
             * Only return author when relationship is loaded.
             */
            'author' => $this->whenLoaded('author', fn() => [
                'id'         => $this->author->id,
                'name'       => $this->author->name,
                'avatar_url' => $this->author->avatar_url,
            ]),
        ];
    }
}