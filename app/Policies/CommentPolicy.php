<?php

namespace App\Policies;

use App\Models\Comment;
use App\Models\User;

class CommentPolicy
{
    public function update(User $user, Comment $comment): bool
    {
        if ((string) $comment->user_id !== (string) $user->getKey() || $comment->trashed()) {
            return false;
        }

        $window = config('commentables.edit_window_minutes');

        return ! $window || $comment->created_at->gte(now()->subMinutes((int) $window));
    }

    public function delete(User $user, Comment $comment): bool
    {
        return (string) $comment->user_id === (string) $user->getKey() || $this->isAdmin($user);
    }

    private function isAdmin(User $user): bool
    {
        return (bool) ($user->is_admin ?? false)
            || (method_exists($user, 'hasRole') && $user->hasRole('admin'));
    }
}