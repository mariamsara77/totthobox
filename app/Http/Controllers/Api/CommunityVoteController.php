<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommunityAnswer;
use App\Models\CommunityPost;
use App\Models\CommunityVote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommunityVoteController extends Controller
{
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => ['required', Rule::in(['post', 'answer'])],
            'target_id' => ['required', function ($attribute, $value, $fail) {
                if (! is_string($value) && ! is_int($value)) {
                    $fail('The target id must be a valid string or integer.');
                }
            }],
            'value' => ['required', Rule::in([1, -1])],
        ]);

        $modelClass = $validated['target_type'] === 'post'
            ? CommunityPost::class
            : CommunityAnswer::class;

        $target = $modelClass::findOrFail($validated['target_id']);
        $userId = $request->user()->id;
        $newValue = (int) $validated['value'];

        $result = DB::transaction(function () use ($userId, $modelClass, $target, $newValue): array {
            $existing = CommunityVote::query()
                ->where('user_id', $userId)
                ->where('votable_type', $modelClass)
                ->where('votable_id', $target->id)
                ->lockForUpdate()
                ->first();

            $userVote = 0;

            if (! $existing) {
                CommunityVote::create([
                    'user_id' => $userId,
                    'votable_type' => $modelClass,
                    'votable_id' => $target->id,
                    'value' => $newValue,
                ]);
                $userVote = $newValue;
            } elseif ((int) $existing->value === $newValue) {
                // একই ভোটে আবার ক্লিক করলে ভোট বাতিল হবে
                $existing->delete();
                $userVote = 0;
            } else {
                // Upvote <-> Downvote পরিবর্তন
                $existing->update(['value' => $newValue]);
                $userVote = $newValue;
            }

            $totalVotes = (int) CommunityVote::query()
                ->where('votable_type', $modelClass)
                ->where('votable_id', $target->id)
                ->sum('value');

            $target->update(['votes_count' => $totalVotes]);

            return [
                'votes_count' => $totalVotes,
                'user_vote' => $userVote,
            ];
        });

        return response()->json($result);
    }
}