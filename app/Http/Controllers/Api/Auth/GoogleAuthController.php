<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SocialLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleAuthController extends Controller
{
    public function __construct(
        private readonly SocialLoginService $socialLoginService
    ) {}

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'access_token' => ['required', 'string', 'max:4096'],
        ]);

        try {
            $payload = $this->socialLoginService->fetchGoogleUser($request->access_token);

            if (! $payload) {
                return response()->json([
                    'message' => 'Google account verification failed.',
                ], 401);
            }

            $user = $this->socialLoginService->findOrCreateUser('google', $payload);

            if (! empty($user->status) && $user->status !== 'active') {
                return response()->json([
                    'message' => 'আপনার অ্যাকাউন্ট বর্তমানে সক্রিয় নয়।',
                ], 403);
            }

            return $this->socialLoginService->issueTokenResponse($user, $request, 'web_google_', 12);
        } catch (Throwable $e) {
            Log::error('Google Auth Error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Authentication failed due to server error.',
            ], 500);
        }
    }

    /**
     * Exchange a short-lived server-side OAuth code for application tokens.
     * The code is single-use and expires after two minutes.
     */
    public function exchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:64'],
        ]);

        $userId = Cache::pull('google_exchange:'.$validated['code']);

        if (! $userId) {
            return response()->json([
                'message' => 'Google authentication code is invalid or expired.',
            ], 401);
        }

        $user = User::find($userId);

        if (! $user || ($user->status ?? 'active') !== 'active') {
            return response()->json([
                'message' => 'Google account is not available.',
            ], 403);
        }

        return $this->socialLoginService->issueTokenResponse($user, $request, 'web_google_', 12);
    }

    /**
     * Store a one-time code for the legacy Socialite browser redirect flow.
     */
    public static function issueExchangeCode(User $user): string
    {
        $code = Str::random(64);

        Cache::put(
            'google_exchange:'.$code,
            $user->id,
            now()->addMinutes(2)
        );

        return $code;
    }
}
