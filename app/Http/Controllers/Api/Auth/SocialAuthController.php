<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\SocialLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SocialAuthController extends Controller
{
    public function __construct(
        private readonly SocialLoginService $socialLoginService
    ) {}

    public function githubCallback(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'max:4096'],
            'redirect_uri' => ['nullable', 'url', 'max:2048'],
        ]);

        $clientId = config('services.github.client_id');
        $clientSecret = config('services.github.client_secret');

        if (! $clientId || ! $clientSecret) {
            Log::warning('GitHub OAuth callback called without configured credentials.');

            return response()->json([
                'message' => 'GitHub authentication is not configured.',
            ], 503);
        }

        try {
            $tokenPayload = [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'code' => $request->input('code'),
            ];

            $redirectUri = $request->input('redirect_uri') ?: config('services.github.redirect');
            if ($redirectUri) {
                $tokenPayload['redirect_uri'] = $redirectUri;
            }

            $tokenResponse = Http::timeout(5)
                ->acceptJson()
                ->post('https://github.com/login/oauth/access_token', $tokenPayload);

            $accessToken = $tokenResponse->json('access_token');

            if ($tokenResponse->failed() || ! is_string($accessToken) || $accessToken === '') {
                return response()->json([
                    'message' => 'Github authentication failed.',
                ], 401);
            }

            $payload = $this->fetchGithubUser($accessToken);

            if (! $payload || empty($payload['id'])) {
                return response()->json([
                    'message' => 'Github authentication failed.',
                ], 401);
            }

            $user = $this->socialLoginService->findOrCreateUser('github', $payload);

            if (! empty($user->status) && $user->status !== 'active') {
                return response()->json([
                    'message' => 'আপনার অ্যাকাউন্ট বর্তমানে সক্রিয় নয়।',
                ], 403);
            }

            return $this->socialLoginService->issueTokenResponse($user, $request, 'web_social_', 16);
        } catch (Throwable $e) {
            Log::error('Github Callback Error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Authentication failed due to server error.',
            ], 500);
        }
    }

    public function login(Request $request, string $provider): JsonResponse
    {
        $request->validate([
            'access_token' => ['required', 'string', 'max:4096'],
        ]);

        try {
            $payload = match ($provider) {
                'google' => $this->fetchGoogleUser($request->access_token),
                'github' => $this->fetchGithubUser($request->access_token),
                'facebook' => $this->fetchFacebookUser($request->access_token),
                'twitter' => $this->fetchTwitterUser($request->access_token),
                default => null,
            };

            // Provider ID is mandatory. Email is optional.
            if (! $payload || empty($payload['id'])) {
                return response()->json([
                    'message' => ucfirst($provider).' authentication failed.',
                ], 401);
            }

            $user = $this->socialLoginService->findOrCreateUser($provider, $payload);

            if (! empty($user->status) && $user->status !== 'active') {
                return response()->json([
                    'message' => 'আপনার অ্যাকাউন্ট বর্তমানে সক্রিয় নয়।',
                ], 403);
            }

            return $this->socialLoginService->issueTokenResponse($user, $request, 'web_social_', 16);
        } catch (Throwable $e) {
            Log::error(ucfirst($provider).' Auth Error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Authentication failed due to server error.',
            ], 500);
        }
    }

    // ────────────────────────────────────────────────
    // Provider Fetchers
    // ────────────────────────────────────────────────

    private function fetchGoogleUser(string $token): ?array
    {
        return $this->socialLoginService->fetchGoogleUser($token);
    }

    private function fetchGithubUser(string $token): ?array
    {
        $res = Http::timeout(5)
            ->withToken($token)
            ->acceptJson()
            ->get('https://api.github.com/user');

        if ($res->failed()) {
            return null;
        }

        $email = $res->json('email');

        // GitHub often hides email → fetch primary verified email
        if (! $email) {
            $emailsRes = Http::timeout(5)
                ->withToken($token)
                ->acceptJson()
                ->get('https://api.github.com/user/emails');

            if ($emailsRes->successful()) {
                foreach ($emailsRes->json() ?? [] as $em) {
                    if (($em['primary'] ?? false) && ($em['verified'] ?? false)) {
                        $email = $em['email'];
                        break;
                    }
                }
            }
        }

        return [
            'id' => (string) $res->json('id'),
            'email' => $email,
            'name' => $res->json('name') ?? $res->json('login'),
            'avatar' => $res->json('avatar_url'),
        ];
    }

    private function fetchFacebookUser(string $token): ?array
    {
        $res = Http::timeout(5)
            ->acceptJson()
            ->get('https://graph.facebook.com/v19.0/me', [
                'fields' => 'id,name,email,picture.type(large)',
                'access_token' => $token,
            ]);

        if ($res->failed()) {
            return null;
        }

        return [
            'id' => $res->json('id'),
            'email' => $res->json('email'), // often missing
            'name' => $res->json('name'),
            'avatar' => data_get($res->json(), 'picture.data.url'),
        ];
    }

    private function fetchTwitterUser(string $token): ?array
    {
        // X API v2 – email is rarely available
        $res = Http::timeout(5)
            ->withToken($token)
            ->acceptJson()
            ->get('https://api.twitter.com/2/users/me', [
                'user.fields' => 'profile_image_url,name,username',
            ]);

        if ($res->failed()) {
            return null;
        }

        $data = $res->json('data');

        if (! $data || empty($data['id'])) {
            return null;
        }

        return [
            'id' => $data['id'],
            'email' => $data['email'] ?? null, // almost always null
            'name' => $data['name'] ?? $data['username'] ?? null,
            'avatar' => $data['profile_image_url'] ?? null,
        ];
    }
}
