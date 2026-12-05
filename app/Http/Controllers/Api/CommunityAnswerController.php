<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommunityAnswerResource;
use App\Models\CommunityAnswer;
use App\Models\CommunityPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class CommunityAnswerController extends Controller
{
    public function index(CommunityPost $post): AnonymousResourceCollection
    {
        $answers = CommunityAnswer::query()
            ->where('community_post_id', $post->id)
            ->where('status', 'published')
            ->whereNull('parent_id')
            ->with(['author:id,name', 'replies.author:id,name'])
            ->orderByDesc('is_accepted')
            ->orderByDesc('votes_count')
            ->oldest()
            ->paginate(20);

        return CommunityAnswerResource::collection($answers);
    }

    public function store(Request $request, CommunityPost $post): JsonResponse
    {
        abort_unless($post->status === 'published', 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:3'],
            'parent_id' => ['nullable', 'integer', 'exists:community_answers,id'],
        ]);

        if (! empty($validated['parent_id'])) {
            $parent = CommunityAnswer::find($validated['parent_id']);
            abort_unless($parent && $parent->community_post_id === $post->id, 422);
        }

        $answer = DB::transaction(function () use ($request, $post, $validated): CommunityAnswer {
            $created = CommunityAnswer::create([
                'community_post_id' => $post->id,
                'user_id' => $request->user()->id,
                'parent_id' => $validated['parent_id'] ?? null,
                'body' => $validated['body'],
                'status' => 'published',
            ]);

            $post->increment('comments_count');

            return $created;
        });

        $answer->load('author:id,name');

        return (new CommunityAnswerResource($answer))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, CommunityAnswer $answer): CommunityAnswerResource
    {
        abort_unless($request->user()->id === $answer->user_id || $request->user()->hasRole('admin'), 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:3'],
        ]);

        $answer->update(['body' => $validated['body']]);
        $answer->load('author:id,name');

        return new CommunityAnswerResource($answer);
    }

    public function destroy(Request $request, CommunityAnswer $answer): JsonResponse
    {
        abort_unless($request->user()->id === $answer->user_id || $request->user()->hasRole('admin'), 403);

        DB::transaction(function () use ($answer): void {
            $post = $answer->post;

            if ($post && $post->accepted_answer_id === $answer->id) {
                $post->update([
                    'accepted_answer_id' => null,
                    'is_solved' => false,
                ]);
            }

            $answer->delete();

            if ($post && $post->comments_count > 0) {
                $post->decrement('comments_count');
            }
        });

        return response()->json(['message' => 'Reply deleted successfully.']);
    }
}