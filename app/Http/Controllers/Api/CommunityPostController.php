<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommunityAnswerResource;
use App\Http\Resources\CommunityPostResource;
use App\Models\CommunityAnswer;
use App\Models\CommunityPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommunityPostController extends Controller
{
    /**
     * Get published community posts.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'type' => [
                'nullable',
                Rule::in(['all', 'question', 'article']),
            ],
            'category' => [
                'nullable',
                'string',
                'max:100',
            ],
            'tag' => [
                'nullable',
                'string',
                'max:60',
            ],
            'search' => [
                'nullable',
                'string',
                'max:150',
            ],
            'sort' => [
                'nullable',
                Rule::in(['latest', 'top', 'unsolved']),
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:50',
            ],
        ]);

        $query = CommunityPost::query()
            ->published()
            ->ofType($validated['type'] ?? null)
            ->with([
                'author:id,name,avatar',
                'author.media',
                'media',
            ]);

        // Category filter
        if (! empty($validated['category'])) {
            $query->where(
                'category_slug',
                $validated['category']
            );
        }

        // Tag filter
        if (! empty($validated['tag'])) {
            $query->whereJsonContains(
                'tags',
                mb_strtolower(trim($validated['tag']))
            );
        }

        // Full-text search
        if (! empty($validated['search'])) {
            $query->searchFullText($validated['search']);
        }

        // Sorting
        $sort = $validated['sort'] ?? 'latest';

        if ($sort === 'unsolved') {
            $query
                ->where('type', 'question')
                ->where('is_solved', false)
                ->orderByDesc('published_at')
                ->orderByDesc('created_at');
        } elseif ($sort === 'top') {
            $query
                ->orderByDesc('votes_count')
                ->orderByDesc('published_at')
                ->orderByDesc('created_at');
        } else {
            $query
                ->orderByDesc('is_featured')
                ->orderByDesc('published_at')
                ->orderByDesc('created_at');
        }

        $posts = $query->paginate(
            $validated['per_page'] ?? 15
        );

        return CommunityPostResource::collection($posts);
    }

    /**
     * Get a single post by slug.
     */
    public function show(
        Request $request,
        CommunityPost $post
    ): JsonResponse {
        $isOwnerOrAdmin = $this->canManagePost($request, $post);

        $isPublished = $post->status === 'published'
            && (
                $post->published_at === null
                || $post->published_at->lte(now())
            );

        abort_unless($isPublished || $isOwnerOrAdmin, 404);

        $post->load([
            'author:id,name,avatar',
            'author.media',

            'acceptedAnswer.author:id,name,avatar',
            'acceptedAnswer.author.media',

            'answers' => function ($q): void {
                $q->where('status', 'published')
                    ->whereNull('parent_id')
                    ->with([
                        'author:id,name,avatar',
                        'author.media',

                        'replies' => function ($r): void {
                            $r->where('status', 'published')
                                ->with([
                                    'author:id,name,avatar',
                                    'author.media',
                                ])
                                ->oldest();
                        },
                    ])
                    ->orderByDesc('is_accepted')
                    ->orderByDesc('votes_count')
                    ->oldest();
            },

            'media',
        ]);

        return response()->json([
            'post' => new CommunityPostResource($post),

            'answers' => CommunityAnswerResource::collection(
                $post->answers
            ),
        ]);
    }

    /**
     * Create a new community post.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => [
                'required',
                Rule::in(['question', 'article']),
            ],

            'title' => [
                'required',
                'string',
                'min:8',
                'max:255',
            ],

            'body' => [
                'required',
                'string',
                'min:20',
            ],

            'excerpt' => [
                'nullable',
                'string',
                'max:500',
            ],

            'category_slug' => [
                'nullable',
                'string',
                'max:100',
            ],

            'tags' => [
                'nullable',
                'array',
                'max:5',
            ],

            'tags.*' => [
                'string',
                'max:40',
            ],

            'status' => [
                'nullable',
                Rule::in(['draft', 'published']),
            ],

            'images' => [
                'nullable',
                'array',
                'max:4',
            ],

            'images.*' => [
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:3072',
            ],
        ]);

        $status = $validated['status'] ?? 'published';

        $post = CommunityPost::create([
            'user_id' => $request->user()->id,

            'type' => $validated['type'],

            'title' => trim($validated['title']),

            'body' => $validated['body'],

            'excerpt' => $validated['excerpt']
                ?? $this->makeExcerpt($validated['body']),

            'category_slug' => $validated['category_slug'] ?? null,

            'tags' => $this->normalizeTags(
                $validated['tags'] ?? []
            ),

            'status' => $status,

            'published_at' => $status === 'published'
                ? now()
                : null,
        ]);

        // Upload images to Spatie Media Library.
        foreach ($request->file('images', []) as $file) {
            $post->addMedia($file)
                ->toMediaCollection('community_images');
        }

        $post->load([
            'author:id,name,avatar',
            'author.media',
            'media',
        ]);

        return (new CommunityPostResource($post))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update an existing post.
     */
    public function update(
        Request $request,
        CommunityPost $post
    ): CommunityPostResource {
        abort_unless(
            $this->canManagePost($request, $post),
            403
        );

        $validated = $request->validate([
            'title' => [
                'sometimes',
                'required',
                'string',
                'min:8',
                'max:255',
            ],

            'body' => [
                'sometimes',
                'required',
                'string',
                'min:20',
            ],

            'excerpt' => [
                'sometimes',
                'nullable',
                'string',
                'max:500',
            ],

            'category_slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],

            'tags' => [
                'sometimes',
                'nullable',
                'array',
                'max:5',
            ],

            'tags.*' => [
                'string',
                'max:40',
            ],

            'status' => [
                'sometimes',
                'required',
                Rule::in(['draft', 'published']),
            ],
        ]);

        // Normalize title.
        if (array_key_exists('title', $validated)) {
            $validated['title'] = trim($validated['title']);
        }

        // Recalculate reading time and excerpt when body changes.
        if (array_key_exists('body', $validated)) {
            $validated['reading_time_minutes'] =
                CommunityPost::estimateReadingTime(
                    $validated['body']
                );

            if (
                ! array_key_exists('excerpt', $validated)
                || $validated['excerpt'] === null
            ) {
                $validated['excerpt'] = $this->makeExcerpt(
                    $validated['body']
                );
            }
        }

        // Normalize tags.
        if (array_key_exists('tags', $validated)) {
            $validated['tags'] = $this->normalizeTags(
                $validated['tags']
            );
        }

        // Set publication date when publishing for the first time.
        if (
            ($validated['status'] ?? null) === 'published'
            && $post->published_at === null
        ) {
            $validated['published_at'] = now();
        }

        $post->fill($validated);
        $post->save();

        $post->load([
            'author:id,name',
            'media',
        ]);

        return new CommunityPostResource($post);
    }

    /**
     * Soft delete a post.
     */
    public function destroy(
        Request $request,
        CommunityPost $post
    ): JsonResponse {
        abort_unless(
            $this->canManagePost($request, $post),
            403
        );

        $post->delete();

        return response()->json([
            'message' => 'Post deleted successfully.',
        ]);
    }

    /**
     * Accept an answer for a question.
     */
    public function acceptAnswer(
        Request $request,
        CommunityPost $post,
        CommunityAnswer $answer
    ): JsonResponse {
        // Only the question owner can accept an answer.
        abort_unless(
            (int) $request->user()->id === (int) $post->user_id,
            403
        );

        abort_unless(
            $post->type === 'question',
            422
        );

        DB::transaction(function () use ($post, $answer): void {
            // Lock the post to prevent concurrent acceptance updates.
            $lockedPost = CommunityPost::query()
                ->whereKey($post->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Ensure the answer belongs to this post.
            $lockedAnswer = CommunityAnswer::query()
                ->whereKey($answer->getKey())
                ->where('community_post_id', $lockedPost->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $lockedPost->type === 'question'
                    && $lockedAnswer !== null
                    && $lockedAnswer->status === 'published'
                    && is_null($lockedAnswer->parent_id),
                422
            );

            // Remove previously accepted answers.
            CommunityAnswer::query()
                ->where('community_post_id', $lockedPost->id)
                ->update([
                    'is_accepted' => false,
                ]);

            // Set the new accepted answer.
            $lockedAnswer->update([
                'is_accepted' => true,
            ]);

            // Update the question.
            $lockedPost->update([
                'is_solved' => true,
                'accepted_answer_id' => $lockedAnswer->id,
            ]);
        });

        return response()->json([
            'message' => 'Accepted answer updated.',
            'accepted_answer_id' => $answer->id,
        ]);
    }

    /**
     * Check whether the authenticated user owns the post
     * or has administrator privileges.
     */
    private function canManagePost(
        Request $request,
        CommunityPost $post
    ): bool {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        return (int) $user->id === (int) $post->user_id
            || $user->hasRole('admin');
    }

    /**
     * Normalize post tags.
     */
    private function normalizeTags(?array $tags): array
    {
        return collect($tags ?? [])
            ->map(fn(string $tag): string => mb_strtolower(trim($tag)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Generate an excerpt from post body.
     */
    private function makeExcerpt(string $body): string
    {
        $text = html_entity_decode(
            $body,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        return str(strip_tags($text))
            ->squish()
            ->limit(220)
            ->toString();
    }
}