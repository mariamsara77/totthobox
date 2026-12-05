<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\CommentReaction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommentService
{
    public function listRoots(string $alias, string $commentableId, int|string|null $userId, int $perPage): array
    {
        $this->assertItemExists($alias, $commentableId);

        $paginator = Comment::query()
            ->withApiRelations($userId)
            ->whereIn('commentable_type', Comment::storedTypes($alias))
            ->where('commentable_id', (string) $commentableId)
            ->whereNull('parent_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage)
            ->withQueryString();

        return [
            'paginator' => $paginator,
            'commentable' => [
                'type' => $alias,
                'id' => (string) $commentableId,
            ],
        ];
    }

    public function listReplies(
        string $parentId,
        int|string|null $userId,
        int $perPage,
        ?string $alias,
        ?string $commentableId,
    ): array {
        $parent = Comment::query()->findOrFail($parentId);

        if (
            $alias !== null
            && $alias !== ''
            && ! in_array($parent->commentable_type, Comment::storedTypes($alias), true)
        ) {
            throw ValidationException::withMessages([
                'commentable_type' => 'This reply thread belongs to a different item.',
            ]);
        }

        if (
            $commentableId !== null
            && $commentableId !== ''
            && (string) $commentableId !== (string) $parent->commentable_id
        ) {
            throw ValidationException::withMessages([
                'commentable_id' => 'This reply thread belongs to a different item.',
            ]);
        }

        $paginator = Comment::query()
            ->withApiRelations($userId)
            ->where('parent_id', $parent->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursorPaginate($perPage)
            ->withQueryString();

        return [
            'paginator' => $paginator,
            'commentable' => [
                'type' => $parent->publicType(),
                'id' => (string) $parent->commentable_id,
            ],
        ];
    }

    public function show(Comment $comment, int|string|null $userId): Comment
    {
        return $this->freshForApi($comment, $userId);
    }

    public function create(
        User $user,
        string $alias,
        string $commentableId,
        ?string $parentId,
        string $content,
    ): Comment {
        $this->assertItemExists($alias, $commentableId);

        $content = $this->normalizeContent($content);
        $parent = null;
        $depth = 0;

        if ($parentId) {
            $parent = Comment::query()->findOrFail($parentId);

            if (
                ! in_array($parent->commentable_type, Comment::storedTypes($alias), true)
                || (string) $parent->commentable_id !== (string) $commentableId
            ) {
                throw ValidationException::withMessages([
                    'parent_id' => 'Reply target does not belong to this item.',
                ]);
            }

            $depth = (int) $parent->depth + 1;

            if ($depth > (int) config('comments.max_depth')) {
                throw ValidationException::withMessages([
                    'parent_id' => 'Maximum reply depth reached.',
                ]);
            }
        }

        $window = (int) config('comments.duplicate_window_seconds');

        $duplicate = Comment::query()
            ->where('user_id', $user->id)
            ->whereIn('commentable_type', Comment::storedTypes($alias))
            ->where('commentable_id', (string) $commentableId)
            ->when(
                $parent,
                fn($q) => $q->where('parent_id', $parent->id),
                fn($q) => $q->whereNull('parent_id'),
            )
            ->where('content', $content)
            ->where('created_at', '>=', now()->subSeconds($window))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'content' => 'Duplicate comment. Please wait a moment.',
            ]);
        }

        $comment = new Comment();
        $comment->forceFill([
            'content' => $content,
            'user_id' => $user->id,
            'parent_id' => $parent?->id,
            'depth' => $depth,
            'commentable_type' => $alias,
            'commentable_id' => (string) $commentableId,
        ])->save();

        return $this->freshForApi($comment, $user->id);
    }

    public function update(Comment $comment, string $content, int|string $userId): Comment
    {
        $minutes = config('comments.edit_window_minutes');

        if (
            $minutes !== null
            && $comment->created_at !== null
            && $comment->created_at->lte(now()->subMinutes((int) $minutes))
        ) {
            throw ValidationException::withMessages([
                'content' => 'The edit window for this comment has expired.',
            ]);
        }

        $comment->forceFill([
            'content' => $this->normalizeContent($content),
            'edited_at' => now(),
        ])->save();

        return $this->freshForApi($comment, $userId);
    }

    public function delete(Comment $comment, int|string|null $userId): array
    {
        return DB::transaction(function () use ($comment, $userId): array {
            $comment = Comment::query()->whereKey($comment->id)->lockForUpdate()->firstOrFail();

            if ($comment->replies()->exists()) {
                $comment->reactions()->delete();
                $comment->forceFill([
                    'content' => '',
                    'removed_at' => now(),
                ])->save();

                return [
                    'mode' => 'tombstone',
                    'comment' => $this->freshForApi($comment, $userId),
                    'also_removed_ids' => [],
                ];
            }

            $parent = $comment->parent()->lockForUpdate()->first();
            $comment->reactions()->delete();
            $comment->delete();

            $alsoRemoved = [];
            $ancestor = $parent;

            for ($i = 0; $i < 5 && $ancestor; $i++) {
                if ($ancestor->removed_at === null || $ancestor->replies()->exists()) {
                    break;
                }

                $next = $ancestor->parent()->lockForUpdate()->first();
                $ancestor->reactions()->delete();
                $ancestor->delete();
                $alsoRemoved[] = (string) $ancestor->id;
                $ancestor = $next;
            }

            return [
                'mode' => 'removed',
                'comment' => null,
                'also_removed_ids' => $alsoRemoved,
            ];
        });
    }

    public function react(Comment $comment, User $user, string $type): Comment
    {
        if ($comment->isRemoved()) {
            abort(403, 'You cannot react to a removed comment.');
        }

        try {
            DB::transaction(function () use ($comment, $user, $type): void {
                $existing = CommentReaction::query()
                    ->where('comment_id', $comment->id)
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing && $existing->type === $type) {
                    $existing->delete();

                    return;
                }

                if ($existing) {
                    $existing->forceFill(['type' => $type])->save();

                    return;
                }

                CommentReaction::query()->create([
                    'comment_id' => $comment->id,
                    'user_id' => $user->id,
                    'type' => $type,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
        }

        return $this->freshForApi($comment, $user->id);
    }

    public function freshForApi(Comment $comment, int|string|null $userId): Comment
    {
        return Comment::query()->withApiRelations($userId)->findOrFail($comment->id);
    }

    public function assertItemExists(string $alias, string $commentableId): void
    {
        $class = config("comments.commentables.$alias");

        if (! is_string($class) || ! class_exists($class)) {
            abort(500, "Commentable [$alias] is not configured.");
        }

        abort_unless(
            $class::query()->whereKey($commentableId)->exists(),
            404,
            'Item not found.',
        );
    }

    private function normalizeContent(string $content): string
    {
        $content = strip_tags($content);
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $content = preg_replace("/[ \t]+/u", ' ', $content) ?? $content;
        $content = preg_replace("/\n{3,}/u", "\n\n", $content) ?? $content;
        $content = trim($content);

        if ($content === '') {
            throw ValidationException::withMessages([
                'content' => 'Comment cannot be empty.',
            ]);
        }

        $max = (int) config('comments.max_length');

        if (mb_strlen($content) > $max) {
            throw ValidationException::withMessages([
                'content' => "Comment cannot exceed {$max} characters.",
            ]);
        }

        return $content;
    }
}