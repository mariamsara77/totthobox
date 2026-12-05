<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        // 'sanctum' গার্ড উল্লেখ করায় সেশন কনফ্লিক্ট হবে না
        $user = $request->user('sanctum');

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => $user->avatar_url ?? $user->avatar ?? null,
            'slug' => $user->slug ?? null,
        ]);
    }

    public function search(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = trim($request->input('search', ''));

        $users = User::query()
            ->whereKeyNot(auth()->id())
            ->with(['roles', 'media'])
            ->whereDoesntHave('roles', function ($query) {
                $query->whereIn('name', ['Admin', 'Super Admin']);
            })
            ->when(filled($search), function ($query) use ($search) {
                $query->whereAny(
                    ['name', 'slug'],
                    'like',
                    '%'.$search.'%'
                );
            })
            // MariaDB / MySQL nulls-last ordering
            ->orderByRaw('last_active_at IS NULL ASC')
            ->orderByDesc('last_active_at')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => UserResource::collection($users), // or just $users if you don't use Resource
        ]);
    }
}
