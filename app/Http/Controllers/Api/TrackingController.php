<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Visitor;
use App\Services\VisitorTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TrackingController extends Controller
{
    public function __construct(
        protected VisitorTrackingService $trackingService
    ) {}

    /**
     * Sync PWA install status from the frontend.
     */
    public function syncPwaStatus(Request $request): JsonResponse
    {
        $request->validate([
            'is_pwa'        => ['required', 'boolean'],
            'has_installed' => ['nullable', 'boolean'],
            'visitor_id'    => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $visitor = $this->trackingService->resolveVisitor($request);

            if (! $visitor) {
                return response()->json(['status' => 'ignored'], 200);
            }

            $isPwa        = $request->boolean('is_pwa');
            $hasInstalled = $request->boolean('has_installed');

            $updateData = [
                'is_pwa'       => $isPwa,
                'last_seen_at' => now(),
            ];

            // একবার true হলে sticky — আর false করা যাবে না
            if ($hasInstalled || $isPwa) {
                $updateData['has_installed_pwa'] = true;
            }

            $visitor->update($updateData);
            $this->trackingService->bustVisitorCache($visitor->hash);

            return response()->json([
                'status'        => 'success',
                'is_pwa'        => $isPwa,
                'has_installed' => (bool) $visitor->has_installed_pwa,
                'visitor_id'    => $visitor->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('PWA Sync Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            // Client retry এড়াতে 200
            return response()->json(['status' => 'error'], 200);
        }
    }

    /**
     * Track client-side events (page view, page leave, click, system, custom).
     */
    public function trackEvent(Request $request): JsonResponse
    {
        $request->validate([
            'event_uuid' => ['nullable', 'uuid'],
            'category'   => ['nullable', 'string', 'max:50'],
            'action'     => ['nullable', 'string', 'max:50'],
            'label'      => ['nullable', 'string', 'max:100'],
            'visitor_id' => ['nullable', 'string', 'max:120'],
            'payload'    => ['nullable', 'array', 'max:100'],
        ]);

        $payload = (array) $request->input('payload', []);

        if (strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') > 32768) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Tracking payload too large.',
            ], 413);
        }

        try {
            $visitor = $this->trackingService->resolveVisitor($request);

            if (! $visitor) {
                return response()->json(['status' => 'ignored'], 200);
            }

            $category = trim((string) $request->input('category', ''));
            $action   = trim((string) $request->input('action', ''));

            $category = $category !== '' ? $category : 'interaction';
            $action   = $action !== '' ? $action : 'click';

            if ($request->filled('event_uuid') && is_string($request->input('event_uuid'))) {
                $payload['event_uuid'] = $request->input('event_uuid');
            }

            $label = $payload['label'] ?? $request->input('label');
            $label = is_scalar($label) ? (string) $label : null;

            // system → device specs আপডেট
            if ($category === 'system') {
                $this->updateVisitorSpecs($visitor, $payload);
            }

            // page.view → Visitor + Session + PageView pipeline (একই visitor pass করা হচ্ছে)
            if ($category === 'page' && $action === 'view') {
                $this->handlePageView($request, $visitor, $payload);
            }

            // page.leave → view_duration আপডেট
            if ($category === 'page' && $action === 'leave') {
                $this->trackingService->recordPageDuration($visitor, $payload);
            }

            // সব ইভেন্ট সেভ
            $this->trackingService->trackEvent($visitor, $category, $action, $label, $payload);

            return response()->json(['status' => 'success']);
        } catch (\Throwable $e) {
            Log::error('Tracking Controller Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return response()->json(['status' => 'error'], 500);
        }
    }

    /* -----------------------------------------------------------------
     |  PRIVATE HELPERS
     | ----------------------------------------------------------------- */

    private function handlePageView(Request $request, Visitor $visitor, array $payload): void
    {
        // API endpoint এর নিজের URL নয়, frontend এর page URL দরকার
        $url = $payload['url'] ?? $request->headers->get('referer');

        if (! is_string($url) || trim($url) === '') {
            return;
        }

        $path = $payload['path'] ?? (parse_url($url, PHP_URL_PATH) ?: '/');

        $this->trackingService->processTrackingPayload([
            'ip'           => $request->ip(),
            'user_agent'   => (string) $request->userAgent(),
            'hash'         => $visitor->hash,
            'url'          => $url,
            'route_name'   => $this->guessRouteName(
                is_string($path) ? $path : '/',
                is_string($payload['route_name'] ?? null) ? $payload['route_name'] : null
            ),
            'referer'      => $payload['referrer'] ?? $request->headers->get('referer'),
            'user_id'      => $this->trackingService->resolveUserId($request),
            'is_pwa'       => $this->trackingService->resolveIsPwa($request) || ! empty($payload['is_pwa']),
            'utm_source'   => $payload['utm_source'] ?? null,
            'utm_medium'   => $payload['utm_medium'] ?? null,
            'utm_campaign' => $payload['utm_campaign'] ?? null,
            'load_time_ms' => (int) ($payload['load_time_ms'] ?? 0),
            'page_title'   => is_string($payload['title'] ?? null) ? $payload['title'] : null,
            'timestamp'    => now()->toISOString(),
        ], $visitor);
    }

    /**
     * Totthobox এর URL structure থেকে route_name বানায়।
     * Frontend নিজে route_name পাঠালে সেটাই ব্যবহার হয়।
     */
    private function guessRouteName(?string $path, ?string $frontendName = null): ?string
    {
        if ($frontendName) {
            return Str::limit($frontendName, 100, '');
        }

        $segments = array_values(array_filter(explode('/', trim((string) $path, '/'))));

        if (empty($segments)) {
            return 'home';
        }

        $first = Str::lower($segments[0]);

        // দুই-স্তরের section: /islam/basic, /islam/dowan
        if ($first === 'islam') {
            $sub = Str::lower($segments[1] ?? 'index');

            return Str::limit(count($segments) > 2 ? "islam.{$sub}.show" : "islam.{$sub}", 100, '');
        }

        return Str::limit(count($segments) === 1 ? "{$first}.index" : "{$first}.show", 100, '');
    }

    /**
     * System event থেকে device / timezone / app version আপডেট।
     */
    private function updateVisitorSpecs(Visitor $visitor, array $data): void
    {
        $update = [];

        if (! empty($data['timezone']) && is_string($data['timezone'])) {
            $update['timezone'] = Str::limit($data['timezone'], 64, '');
        }

        if (! empty($data['app_version']) && is_string($data['app_version'])) {
            $update['app_version'] = Str::limit($data['app_version'], 32, '');
        }

        $model = isset($data['device_model']) && is_string($data['device_model'])
            ? trim($data['device_model'])
            : '';

        $res = isset($data['screen_res']) && is_string($data['screen_res'])
            && preg_match('/^\d{2,5}x\d{2,5}$/', $data['screen_res'])
            ? $data['screen_res']
            : '';

        if ($model !== '' || $res !== '') {
            $segments = $model !== ''
                ? [$model]
                : array_values(array_filter(
                    array_map('trim', explode('|', (string) $visitor->device_model)),
                    fn($s) => $s !== '' && ! preg_match('/^\d{2,5}x\d{2,5}$/', $s)
                ));

            if ($res !== '') {
                $segments[] = $res;
            }

            $update['device_model'] = Str::limit(implode(' | ', $segments), 120, '');
        }

        // শুধু যা সত্যিই বদলেছে
        $update = array_filter(
            $update,
            fn($value, $key) => (string) $visitor->{$key} !== (string) $value,
            ARRAY_FILTER_USE_BOTH
        );

        if (empty($update)) {
            return;
        }

        $update['last_seen_at'] = now();
        $visitor->update($update);

        $this->trackingService->bustVisitorCache($visitor->hash);
    }
}