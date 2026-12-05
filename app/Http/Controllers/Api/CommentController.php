<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Comment\StoreCommentRequest;
use App\Http\Requests\Comment\UpdateCommentRequest;
use App\Http\Resources\CommentResource;
use App\Models\Comment;
use App\Models\CommentReaction;
use App\Support\Commentables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CommentController extends Controller
{
    /** GET /comments?type=&id=&sort=latest|oldest|popular&per_page= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:50'],
            'id' => ['required', 'regex:/^[\w\-]+$/', 'max:64'],
            'sort' => ['nullable', Rule::in(['latest', 'oldest', 'popular'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $class = $this->commentableClass($data['type']);
        $viewer = $request->user('sanctum');

        $query = Comment::withMeta()
            ->where('commentable_type', $class)
            ->where('commentable_id', $data['id'])
            ->whereNull('parent_id');

        $this->applySort($query, $data['sort'] ?? 'latest');

        $roots = $query->paginate($data['per_page'] ?? 10);

        $replies = $roots->isEmpty()
            ? collect()
            : Comment::withMeta()->whereIn('root_id', $roots->getCollection()->pluck('id'))->oldest()->get();

        $this->hydrate($roots->getCollection()->concat($replies), $viewer);

        return CommentResource::collection($roots->getCollection())->additional([
            'meta' => [
                'current_page' => $roots->currentPage(),
                'last_page' => $roots->lastPage(),
                'per_page' => $roots->perPage(),
                'total' => $roots->total(), // root comment
                'total_comments' => Comment::where('commentable_type', $class)
                    ->where('commentable_id', $data['id'])->count(), // reply shoho
            ],
        ]);
    }

    /** GET /comments/{comment} - ekta comment + tar reply tree (permalink-er jonno) */
    public function show(Request $request, Comment $comment): CommentResource
    {
        return new CommentResource($this->thread($comment, $request->user('sanctum')));
    }

    /** POST /comments */
    public function store(StoreCommentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $class = $this->commentableClass($data['type']);

        abort_unless($class::query()->whereKey($data['id'])->exists(), 404, 'Target item not found.');

        $depth = 0;
        $parentId = null;
        $rootId = null;

        if (! empty($data['parent_id'])) {
            $parent = Comment::find($data['parent_id']); // soft-deleted hole null

            abort_if($parent === null, 404, 'Parent comment not found.');
            abort_unless(
                $parent->commentable_type === $class && (string) $parent->commentable_id === (string) $data['id'],
                422,
                'Parent comment does not belong to this item.'
            );
            abort_if($parent->depth >= (int) config('commentables.max_depth', 3), 422, 'Maximum reply depth reached.');

            $parentId = $parent->id;
            $rootId = $parent->root_id ?? $parent->id;
            $depth = $parent->depth + 1;
        }

        $comment = Comment::create([
            'content' => $data['content'],
            'user_id' => $request->user()->getKey(),
            'parent_id' => $parentId,
            'root_id' => $rootId,
            'depth' => $depth,
            'commentable_id' => $data['id'],
            'commentable_type' => $class,
        ]);

        return (new CommentResource($this->thread($comment, $request->user())))
            ->additional(['message' => 'মন্তব্য সফলভাবে যোগ করা হয়েছে!'])
            ->response()
            ->setStatusCode(201);
    }

    /** PATCH /comments/{comment} */
    public function update(UpdateCommentRequest $request, Comment $comment): CommentResource
    {
        Gate::authorize('update', $comment);

        $content = $request->validated('content');

        if ($content !== $comment->content) {
            $comment->update(['content' => $content, 'edited_at' => now()]);
        }

        return (new CommentResource($this->thread($comment, $request->user())))
            ->additional(['message' => 'মন্তব্য আপডেট করা হয়েছে!']);
    }

    /** DELETE /comments/{comment} - comment + tar sob reply soft delete */
    public function destroy(Comment $comment): JsonResponse
    {
        Gate::authorize('delete', $comment);

        DB::transaction(function () use ($comment): void {
            $ids = [$comment->id];
            $frontier = [$comment->id];

            while ($frontier !== []) {
                $frontier = Comment::whereIn('parent_id', $frontier)->pluck('id')->all();
                $ids = array_merge($ids, $frontier);
            }

            Comment::whereIn('id', $ids)->delete();
        });

        return response()->json([
            'message' => 'মন্তব্য সফলভাবে মুছে ফেলা হয়েছে!',
            'deleted_id' => $comment->id,
        ]);
    }

    /** PUT /comments/{comment}/reaction  body: {"reaction": "like"|"dislike"|null} (null = reaction soriye nao) */
    public function react(Request $request, Comment $comment): JsonResponse
    {
        $data = $request->validate([
            'reaction' => ['present', 'nullable', Rule::in(['like', 'dislike'])],
        ]);

        $userId = $request->user()->getKey();

        if ($data['reaction'] === null) {
            CommentReaction::where('comment_id', $comment->id)->where('user_id', $userId)->delete();
        } else {
            CommentReaction::updateOrCreate(
                ['comment_id' => $comment->id, 'user_id' => $userId],
                ['type' => $data['reaction']],
            );
        }

        $fresh = Comment::withMeta()->findOrFail($comment->id);

        return response()->json([
            'message' => 'আপনার রিয়্যাকশন সফলভাবে রেকর্ড করা হয়েছে!',
            'data' => [
                'likes' => (int) $fresh->likes_count,
                'dislikes' => (int) $fresh->dislikes_count,
                'my_reaction' => $data['reaction'],
            ],
        ]);
    }

    // ------------------------------------------------------------------

    private function commentableClass(string $type): string
    {
        $class = Commentables::resolve($type);
        abort_if($class === null, 422, 'Unsupported commentable type.');

        return $class;
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->oldest(),
            'popular' => $query->orderByDesc('likes_count')->latest(),
            default => $query->latest(),
        };
    }

    /** Ekta comment-er pura thread (root + sob descendant) load kore tar node ta return kore */
    private function thread(Comment $comment, $viewer): Comment
    {
        $rootId = $comment->root_id ?? $comment->id;

        $thread = Comment::withMeta()
            ->where(fn(Builder $q) => $q->whereKey($rootId)->orWhere('root_id', $rootId))
            ->oldest()
            ->get();

        $this->hydrate($thread, $viewer);

        return $thread->firstWhere('id', $comment->id) ?? abort(404);
    }

    /** my_reaction (1 query) boshay ar flat list theke reply tree banay (in-memory) */
    private function hydrate(Collection $comments, $viewer): void
    {
        $mine = $viewer && $comments->isNotEmpty()
            ? CommentReaction::where('user_id', $viewer->getKey())
            ->whereIn('comment_id', $comments->pluck('id'))
            ->pluck('type', 'comment_id')
            : collect();

        $byParent = $comments->groupBy('parent_id');

        foreach ($comments as $comment) {
            $comment->setAttribute('my_reaction', $mine[$comment->id] ?? null);
            $comment->setRelation('replies', $byParent->get($comment->id, collect())->values());
        }
    }
}