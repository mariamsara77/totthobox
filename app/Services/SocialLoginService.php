<?php

namespace App\Services;

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SocialLoginService
{
    /**
     * Fetch verified Google user profile from an OAuth access token.
     */
    public function fetchGoogleUser(string $accessToken): ?array
    {
        $response = Http::timeout(5)
            ->acceptJson()
            ->get('https://www.googleapis.com/oauth2/v3/userinfo', [
                'access_token' => $accessToken,
            ]);

        if ($response->failed()) {
            return null;
        }

        $payload = $response->json();
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $googleId = trim((string) ($payload['sub'] ?? ''));

        if ($email === '' || $googleId === '' || empty($payload['email_verified'])) {
            return null;
        }

        return [
            'id' => $googleId,
            'email' => $email,
            'name' => $payload['name'] ?? null,
            'avatar' => $payload['picture'] ?? null,
            'email_verified' => true,
        ];
    }

    /**
     * Find or create a user for the given social provider inside a transaction.
     */
    public function findOrCreateUser(string $provider, array $payload): User
    {
        $socialId = (string) $payload['id'];
        $email = ! empty($payload['email']) ? strtolower(trim((string) $payload['email'])) : null;
        $providerIdColumn = $provider.'_id';

        return DB::transaction(function () use ($payload, $email, $socialId, $providerIdColumn): User {
            $user = User::where($providerIdColumn, $socialId)->first();

            if (! $user && $email) {
                $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
            }

            if ($user) {
                $user->forceFill([
                    $providerIdColumn => $user->$providerIdColumn ?: $socialId,
                    'email_verified_at' => $user->email_verified_at ?? ($email ? now() : null),
                    'status' => $user->status ?: 'active',
                    'avatar' => $user->avatar ?: ($payload['avatar'] ?? null),
                    'name' => $user->name ?: ($payload['name'] ?? 'User'),
                ])->save();

                return $user;
            }

            $user = User::create([
                'name' => $payload['name'] ?? 'User',
                'email' => $email,
                $providerIdColumn => $socialId,
                'avatar' => $payload['avatar'] ?? null,
                'email_verified_at' => $email ? now() : null,
                'password' => bcrypt(Str::random(40)),
                'status' => 'active',
            ]);

            if (method_exists($user, 'assignRole')) {
                $user->assignRole('user');
            }

            return $user;
        });
    }

    /**
     * Issue Sanctum access token and rotated refresh token response.
     */
    public function issueTokenResponse(
        User $user,
        Request $request,
        string $tokenPrefix = 'web_social_',
        int $fingerprintLength = 12
    ): JsonResponse {
        $fingerprint = substr(md5($request->userAgent().$request->ip()), 0, $fingerprintLength);

        $user->tokens()
            ->where('name', $tokenPrefix.$fingerprint)
            ->delete();

        $accessToken = $user
            ->createToken($tokenPrefix.$fingerprint)
            ->plainTextToken;

        $refreshToken = RefreshToken::issue($user, $fingerprint);

        return response()->json([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'user' => $user->only([
                'id',
                'name',
                'email',
                'slug',
                'avatar_url',
            ]),
        ]);
    }
}
