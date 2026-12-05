<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommunityPostResource;
use App\Models\CommunityPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class MyCommunityPostController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', 'draft', 'pending', 'published', 'rejected'])],
            'type' => ['nullable', Rule::in(['all', 'question', 'article'])],
            'search' => ['nullable', 'string', 'max:150'],
            'sort' => ['nullable', Rule::in(['latest', 'views', 'votes'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = CommunityPost::query()
            ->where('user_id', $request->user()->id)
            ->withCount([
                'votes as upvotes_count' => fn($q) => $q->where('value', 1),
                'votes as downvotes_count' => fn($q) => $q->where('value', -1),
            ])
            ->with('media');

        if (! empty($validated['status']) && $validated['status'] !== 'all') {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['type']) && $validated['type'] !== 'all') {
            $query->where('type', $validated['type']);
        }

        if (! empty($validated['search'])) {
            $query->where('title', 'like', '%' . $validated['search'] . '%');
        }

        match ($validated['sort'] ?? 'latest') {
            'views' => $query->orderByDesc('views_count'),
            'votes' => $query->orderByDesc('votes_count'),
            default => $query->latest('created_at'),
        };

        return CommunityPostResource::collection(
            $query->paginate($validated['per_page'] ?? 15)
        );
    }

    public function stats(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $byStatus = CommunityPost::query()
            ->where('user_id', $userId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totals = CommunityPost::query()
            ->where('user_id', $userId)
            ->selectRaw('COALESCE(SUM(views_count),0) as views, COALESCE(SUM(votes_count),0) as votes, COALESCE(SUM(comments_count),0) as answers')
            ->first();

        return response()->json([
            'total_posts' => (int) $byStatus->sum(),
            'draft' => (int) ($byStatus['draft'] ?? 0),
            'pending' => (int) ($byStatus['pending'] ?? 0),
            'published' => (int) ($byStatus['published'] ?? 0),
            'rejected' => (int) ($byStatus['rejected'] ?? 0),
            'total_views' => (int) $totals->views,
            'total_votes' => (int) $totals->votes,
            'total_answers' => (int) $totals->answers,
        ]);
    }

    /**
     * Method name 'show' hoyar karone resource automatic body include kore.
     */
    public function show(Request $request, CommunityPost $post): CommunityPostResource
    {
        abort_unless((int) $post->user_id === (int) $request->user()->id, 404);

        $post->loadCount([
            'votes as upvotes_count' => fn($q) => $q->where('value', 1),
            'votes as downvotes_count' => fn($q) => $q->where('value', -1),
        ])->load('media');

        return new CommunityPostResource($post);
    }
}