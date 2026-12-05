<?php

namespace App\Services;

use App\Jobs\TrackVisitorJob;
use App\Models\PageView;
use App\Models\Visitor;
use App\Models\VisitorEvent;
use App\Models\VisitorSession;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jenssegers\Agent\Agent;
use Stevebauman\Location\Facades\Location;

class VisitorTrackingService
{
    public const CLIENT_ID_PATTERN = '/^visitor_[A-Za-z0-9_-]{8,100}$/D';

    /** Existing ChatSession visitor_id এর সাথে compatible রাখতে prefix একই রাখা হয়েছে */
    private const CLIENT_HASH_PREFIX = 'ai-chat-visitor:';

    private const SESSION_TTL_MINUTES = 30;

    /** URL থেকে এই query key গুলো সবসময় মুছে ফেলা হয় (token leak ঠেকাতে) */
    private const SENSITIVE_QUERY_KEYS = [
        'token',
        'code',
        'state',
        'password',
        'pass',
        'email',
        'otp',
        'access_token',
        'id_token',
        'refresh_token',
        'api_key',
        'key',
        'secret',
        'signature',
        'session',
    ];

    protected Agent $agent;

    public function __construct()
    {
        $this->agent = new Agent;
    }

    /* -----------------------------------------------------------------
     |  REQUEST → VISITOR RESOLUTION
     | ----------------------------------------------------------------- */

    /**
     * Client-side visitor id (X-Visitor-Id header / visitor_id field) বের করে।
     */
    public function extractClientId(Request $request): ?string
    {
        $candidates = [
            $request->header('X-Visitor-Id'),
            $request->query('visitor_id'),
            $request->input('visitor_id'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $candidate = trim($candidate);

            if ($candidate !== '' && preg_match(self::CLIENT_ID_PATTERN, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Client id থাকলে সেটা থেকে, না থাকলে ip + user-agent থেকে hash বানায়।
     */
    public function resolveHash(Request $request): string
    {
        $clientId = $this->extractClientId($request);

        if ($clientId) {
            return hash('sha256', self::CLIENT_HASH_PREFIX . $clientId);
        }

        return $this->makeHash((string) $request->ip(), (string) $request->userAgent());
    }

    /**
     * Sanctum Bearer token এবং web session দুটোই support করে।
     */
    public function resolveUserId(Request $request): ?int
    {
        $id = null;

        try {
            $id = $request->user('sanctum')?->getAuthIdentifier();

            if (! $id && ! $request->is('api/*')) {
                $id = Auth::id();
            }
        } catch (\Throwable $e) {
            // guard resolve না হলে guest হিসেবে ধরা হবে
        }

        return $id ? (int) $id : null;
    }

    /**
     * Controller গুলোর জন্য একমাত্র entry point:
     * middleware attach করা visitor → client id → ip/ua fallback।
     */
    public function resolveVisitor(Request $request): ?Visitor
    {
        $visitor = $request->attributes->get('current_visitor');

        if (! $visitor instanceof Visitor) {
            $visitor = $this->getOrCreateVisitor($request);
        }

        if (! $visitor) {
            return null;
        }

        $userId = $this->resolveUserId($request);

        if ($userId && (int) $visitor->user_id !== $userId) {
            $visitor->forceFill(['user_id' => $userId])->saveQuietly();
            $this->bustVisitorCache($visitor->hash);
        }

        return $visitor;
    }

    public function getOrCreateVisitor(Request $request): ?Visitor
    {
        // Client id থাকলে সেই visitor
        $visitor = $this->getOrCreateAiChatVisitor($request);

        if ($visitor) {
            return $visitor;
        }

        // Client id নেই → bot হলে track করব না
        $this->agent->setUserAgent((string) $request->userAgent());

        if ($this->agent->isRobot()) {
            return null;
        }

        return $this->getOrCreateVisitorFromData([
            'ip'         => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'user_id'    => $this->resolveUserId($request),
            'is_pwa'     => $this->resolveIsPwa($request),
        ]);
    }

    public function getOrCreateAiChatVisitor(Request $request): ?Visitor
    {
        $clientId = $this->extractClientId($request);

        if (! $clientId) {
            return null;
        }

        $ip       = (string) $request->ip();
        $ua       = (string) $request->userAgent();
        $userId   = $this->resolveUserId($request);
        $hash     = hash('sha256', self::CLIENT_HASH_PREFIX . $clientId);
        $cacheKey = "visitor:{$hash}";

        $visitor = Visitor::where('hash', $hash)->first();

        if ($visitor) {
            Cache::put($cacheKey, $visitor, now()->addMinutes(30));

            return $visitor;
        }

        // পুরোনো ip+ua record থাকলে reuse (ChatSession link ঠিক রাখতে)।
        // অন্য কোনো logged-in user এর record হলে নেওয়া হবে না।
        $legacyHash = $this->makeHash($ip, $ua);
        $legacy     = Visitor::where('hash', $legacyHash)->first();

        if ($legacy && ($legacy->user_id === null || (int) $legacy->user_id === (int) $userId)) {
            $legacy->forceFill([
                'hash'         => $hash,
                'ip_address'   => $ip,
                'last_seen_at' => now(),
            ])->saveQuietly();

            $this->bustVisitorCache($legacyHash);
            Cache::put($cacheKey, $legacy, now()->addMinutes(30));

            return $legacy;
        }

        return $this->getOrCreateVisitorFromData([
            'ip'         => $ip,
            'user_agent' => $ua,
            'user_id'    => $userId,
            'is_pwa'     => $this->resolveIsPwa($request),
            'hash'       => $hash,
        ]);
    }

    /* -----------------------------------------------------------------
     |  DISPATCH (server-rendered / Laravel page হিটের জন্য)
     | ----------------------------------------------------------------- */

    public function dispatchTracking(Request $request): void
    {
        $this->agent->setUserAgent($request->userAgent() ?? '');

        if ($this->agent->isRobot()) {
            return;
        }

        $payload = [
            'ip'           => $request->ip(),
            'user_agent'   => (string) $request->userAgent(),
            'hash'         => $this->resolveHash($request),
            'url'          => $request->fullUrl(),
            'route_name'   => $request->route()?->getName(),
            'referer'      => $request->headers->get('referer'),
            'user_id'      => $this->resolveUserId($request),
            'is_pwa'       => $this->resolveIsPwa($request),
            'utm_source'   => $request->query('utm_source'),
            'utm_medium'   => $request->query('utm_medium'),
            'utm_campaign' => $request->query('utm_campaign'),
            'load_time_ms' => defined('LARAVEL_START')
                ? (int) round((microtime(true) - LARAVEL_START) * 1000)
                : 0,
            'page_title'   => config('app.current_page_title'),
            'timestamp'    => now()->toISOString(),
        ];

        TrackVisitorJob::dispatch($payload)->onQueue('tracking');
    }

    /**
     * Job (একটি আর্গুমেন্ট) এবং Controller (visitor সহ) দুজনেই call করতে পারে।
     */
    public function processTrackingPayload(array $data, ?Visitor $visitor = null): void
    {
        try {
            $this->agent->setUserAgent($data['user_agent'] ?? '');

            $visitor ??= $this->getOrCreateVisitorFromData($data);

            if (! $visitor) {
                return;
            }

            $session = $this->ensureSession($visitor, $data);

            $this->touchVisitor($visitor, isset($data['user_id']) ? (int) $data['user_id'] : null);
            $this->touchSession($session);
            $this->recordPageViewFromData($visitor, $session, $data);
        } catch (\Throwable $e) {
            Log::error('VisitorTrackingService::processTrackingPayload failed', [
                'message' => $e->getMessage(),
                'url'     => $data['url'] ?? null,
            ]);
            throw $e;
        }
    }

    /* -----------------------------------------------------------------
     |  EVENTS
     | ----------------------------------------------------------------- */

    public function trackEvent(
        Visitor $visitor,
        string $category,
        string $action,
        ?string $label = null,
        array $payload = []
    ): bool {
        try {
            $session = $this->ensureSession($visitor, $payload);

            $eventUuid = isset($payload['event_uuid']) && Str::isUuid((string) $payload['event_uuid'])
                ? (string) $payload['event_uuid']
                : (string) Str::uuid();

            if (VisitorEvent::where('event_uuid', $eventUuid)->exists()) {
                return false;
            }

            try {
                VisitorEvent::create([
                    'session_id'     => $session->id,
                    'visitor_id'     => $visitor->id,
                    'event_uuid'     => $eventUuid,
                    'event_category' => Str::limit($category, 50, ''),
                    'event_action'   => Str::limit($action, 50, ''),
                    'event_label'    => $label !== null && $label !== '' ? Str::limit($label, 100, '') : null,
                    'payload'        => $payload,
                    'created_at'     => now(),
                ]);
            } catch (QueryException $e) {
                if ($this->isDuplicateEntry($e)) {
                    return false;
                }
                throw $e;
            }

            $this->touchVisitor($visitor);
            $this->touchSession($session);

            return true;
        } catch (\Throwable $e) {
            Log::error('Event tracking failed', [
                'message'  => $e->getMessage(),
                'category' => $category,
                'action'   => $action,
            ]);

            return false;
        }
    }

    /**
     * page.leave event থেকে সর্বশেষ PageView এর duration (সেকেন্ড) আপডেট করে।
     */
    public function recordPageDuration(Visitor $visitor, array $payload): void
    {
        $url = $this->sanitizeUrl($payload['url'] ?? null);
        $ms  = (int) ($payload['duration_ms'] ?? 0);

        if ($url === '' || $ms <= 0) {
            return;
        }

        $seconds = (int) min(round($ms / 1000), 6 * 3600);

        $pageView = PageView::where('visitor_id', $visitor->id)
            ->where('url_hash', sha1($url))
            ->orderByDesc('id')
            ->first();

        if ($pageView) {
            $pageView->update(['view_duration' => $seconds]);
        }
    }

    /* -----------------------------------------------------------------
     |  VISITOR CREATION (race-condition safe)
     | ----------------------------------------------------------------- */

    public function getOrCreateVisitorFromData(array $data): ?Visitor
    {
        $ip   = (string) ($data['ip'] ?? request()->ip());
        $ua   = (string) ($data['user_agent'] ?? request()->userAgent());
        $hash = $data['hash'] ?? $this->makeHash($ip, $ua);

        $cacheKey = "visitor:{$hash}";

        // 1. Cache
        $cached = Cache::get($cacheKey);
        if ($cached instanceof Visitor) {
            return $cached;
        }

        // 2. DB
        $visitor = Visitor::where('hash', $hash)->first();
        if ($visitor) {
            Cache::put($cacheKey, $visitor, now()->addMinutes(30));

            return $visitor;
        }

        // 3. Enrich
        $this->agent->setUserAgent($ua);

        $browserFamily = $data['browser_family'] ?? ($this->agent->browser() ?: null);
        $osFamily      = $data['os_family'] ?? ($this->agent->platform() ?: null);
        $deviceType    = $data['device_type'] ?? $this->getDeviceType();
        $isBot         = $data['is_bot'] ?? $this->agent->isRobot();

        $countryCode = $data['country_code'] ?? null;
        $cityName    = $data['city_name'] ?? null;

        if (! $countryCode || ! $cityName) {
            $geo         = $this->lookupLocation($ip);
            $countryCode = $countryCode ?: ($geo['country_code'] ?? null);
            $cityName    = $cityName ?: ($geo['city_name'] ?? null);
        }

        $isPwa = (bool) ($data['is_pwa'] ?? false);

        // 4. Create (duplicate হলে আবার fetch)
        try {
            $visitor = Visitor::create([
                'hash'              => $hash,
                'user_id'           => $data['user_id'] ?? null,
                'ip_address'        => $ip,
                'browser_family'    => $browserFamily,
                'os_family'         => $osFamily,
                'device_type'       => $deviceType,
                'country_code'      => $countryCode,
                'city_name'         => $cityName,
                'is_bot'            => (bool) $isBot,
                'is_pwa'            => $isPwa,
                'has_installed_pwa' => $isPwa,
                'first_seen_at'     => now(),
                'last_seen_at'      => now(),
            ]);

            Cache::put($cacheKey, $visitor, now()->addMinutes(30));

            return $visitor;
        } catch (QueryException $e) {
            if ($this->isDuplicateEntry($e)) {
                $visitor = Visitor::where('hash', $hash)->first();

                if ($visitor) {
                    Cache::put($cacheKey, $visitor, now()->addMinutes(30));

                    return $visitor;
                }
            }

            throw $e;
        }
    }

    protected function lookupLocation(string $ip): array
    {
        // Private / reserved IP এর জন্য lookup অর্থহীন
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return [];
        }

        return Cache::remember("geo:{$ip}", now()->addDay(), function () use ($ip) {
            try {
                $position = Location::get($ip);

                return $position
                    ? [
                        'country_code' => $position->countryCode ?? null,
                        'city_name'    => $position->cityName ?? null,
                    ]
                    : [];
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    /* -----------------------------------------------------------------
     |  SESSION + PAGE VIEW
     | ----------------------------------------------------------------- */

    public function resolveActiveSession(Visitor $visitor): ?VisitorSession
    {
        $cacheKey  = "visitor:session:{$visitor->id}";
        $sessionId = Cache::get($cacheKey);
        $threshold = now()->subMinutes(self::SESSION_TTL_MINUTES);

        if ($sessionId) {
            $session = VisitorSession::find($sessionId);

            if ($session && $session->last_active_at?->gt($threshold)) {
                return $session;
            }

            Cache::forget($cacheKey);
        }

        $session = VisitorSession::where('visitor_id', $visitor->id)
            ->where('last_active_at', '>', $threshold)
            ->orderByDesc('last_active_at')
            ->first();

        if ($session) {
            Cache::put($cacheKey, $session->id, now()->addMinutes(self::SESSION_TTL_MINUTES + 5));
        }

        return $session;
    }

    /**
     * Active session থাকলে সেটা, না থাকলে lock নিয়ে নতুন বানায় (duplicate session ঠেকাতে)।
     */
    public function ensureSession(Visitor $visitor, array $data = []): VisitorSession
    {
        $session = $this->resolveActiveSession($visitor);

        if ($session) {
            return $session;
        }

        try {
            return Cache::lock("visitor:session:lock:{$visitor->id}", 5)
                ->block(3, function () use ($visitor, $data) {
                    return $this->resolveActiveSession($visitor)
                        ?? $this->createSession($visitor, $data);
                });
        } catch (\Throwable $e) {
            // Lock support না থাকলে বা timeout হলে
            return $this->resolveActiveSession($visitor) ?? $this->createSession($visitor, $data);
        }
    }

    protected function createSession(Visitor $visitor, array $data): VisitorSession
    {
        $source = $this->parseTrafficSource($data['referer'] ?? $data['referrer'] ?? null);

        $session = VisitorSession::create([
            'id'             => (string) Str::uuid(),
            'visitor_id'     => $visitor->id,
            'origin_type'    => $source['type'],
            'origin_source'  => Str::limit((string) $source['source'], 255, ''),
            'entry_url'      => $this->sanitizeUrl($data['url'] ?? null),
            'utm_source'     => isset($data['utm_source']) ? Str::limit((string) $data['utm_source'], 100, '') : null,
            'utm_medium'     => isset($data['utm_medium']) ? Str::limit((string) $data['utm_medium'], 100, '') : null,
            'utm_campaign'   => isset($data['utm_campaign']) ? Str::limit((string) $data['utm_campaign'], 150, '') : null,
            'started_at'     => now(),
            'last_active_at' => now(),
            'hits_count'     => 0,
            'seconds_spent'  => 0,
        ]);

        Cache::put(
            "visitor:session:{$visitor->id}",
            $session->id,
            now()->addMinutes(self::SESSION_TTL_MINUTES + 5)
        );

        return $session;
    }

    public function touchVisitor(Visitor $visitor, ?int $userId = null): void
    {
        $userChanged = $userId !== null && (int) $visitor->user_id !== $userId;

        // একই visitor এর জন্য ১৫ সেকেন্ডে একবারের বেশি write নয়
        if (! $userChanged && ! Cache::add("visitor:touch:{$visitor->id}", 1, 15)) {
            return;
        }

        $visitor->forceFill([
            'last_seen_at' => now(),
            'user_id'      => $userId ?? $visitor->user_id,
        ])->saveQuietly();
    }

    protected function touchSession(VisitorSession $session): void
    {
        $now  = now();
        $last = $session->last_active_at;

        $diff = $last ? $now->timestamp - $last->timestamp : 0;

        // ৫ সেকেন্ডের কম হলে write skip (সময় পরের call এ জমা হবে)
        if ($last && $diff < 5) {
            return;
        }

        $session->forceFill([
            'last_active_at' => $now,
            'seconds_spent'  => $session->seconds_spent + (int) min(max($diff, 0), 300),
        ])->saveQuietly();
    }

    protected function recordPageViewFromData(Visitor $visitor, VisitorSession $session, array $data): void
    {
        $url = $this->sanitizeUrl($data['url'] ?? null);

        if ($url === '') {
            return;
        }

        $urlHash = sha1($url);

        // Atomic dedupe: React StrictMode / double-fire ঠেকায়
        if (! Cache::add("pageview:recent:{$session->id}:{$urlHash}", true, 8)) {
            return;
        }

        $title = $data['page_title'] ?? Str::headline($data['route_name'] ?? 'Home');

        PageView::create([
            'session_id'   => $session->id,
            'visitor_id'   => $visitor->id,
            'url'          => $url,
            'title'        => Str::limit((string) $title, 255, ''),
            'url_hash'     => $urlHash,
            'route_name'   => isset($data['route_name']) ? Str::limit((string) $data['route_name'], 100, '') : null,
            'load_time_ms' => (int) ($data['load_time_ms'] ?? 0),
            'created_at'   => now(),
        ]);

        VisitorSession::where('id', $session->id)->increment('hits_count');
    }

    /* -----------------------------------------------------------------
     |  HELPERS
     | ----------------------------------------------------------------- */

    /**
     * Sensitive query param ও fragment মুছে URL পরিষ্কার করে (সর্বোচ্চ ৫০০ অক্ষর)।
     */
    public function sanitizeUrl(?string $url): string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return Str::limit(strtok($url, '?#') ?: '', 500, '');
        }

        $query = '';

        if (! empty($parts['query'])) {
            parse_str($parts['query'], $params);

            $params = array_filter(
                $params,
                fn($value, $key) => ! in_array(strtolower((string) $key), self::SENSITIVE_QUERY_KEYS, true),
                ARRAY_FILTER_USE_BOTH
            );

            $query = $params ? '?' . http_build_query($params) : '';
        }

        $clean = (isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '')
            . ($parts['path'] ?? '/')
            . $query;

        return Str::limit($clean, 500, '');
    }

    protected function parseTrafficSource(?string $referer): array
    {
        if (! $referer) {
            return ['type' => 'direct', 'source' => 'Direct'];
        }

        $host = strtolower((string) (parse_url($referer, PHP_URL_HOST) ?? ''));

        if ($host === '') {
            return ['type' => 'direct', 'source' => 'Direct'];
        }

        // নিজের site থেকে আসা navigation = direct
        $internalHosts = array_filter([
            parse_url((string) config('app.url'), PHP_URL_HOST),
            parse_url((string) config('app.frontend_url'), PHP_URL_HOST),
        ]);

        foreach ($internalHosts as $internal) {
            if ($this->hostMatches($host, strtolower($internal))) {
                return ['type' => 'direct', 'source' => 'Direct'];
            }
        }

        foreach (['google.', 'bing.', 'yahoo.', 'duckduckgo.', 'baidu.', 'yandex.'] as $engine) {
            if (str_contains($host, $engine) || str_starts_with($host, rtrim($engine, '.'))) {
                return ['type' => 'organic', 'source' => $host];
            }
        }

        $socialDomains = [
            'facebook.com',
            'fb.com',
            'fb.me',
            'instagram.com',
            'x.com',
            't.co',
            'twitter.com',
            'linkedin.com',
            'lnkd.in',
            'tiktok.com',
            'youtube.com',
            'youtu.be',
            'pinterest.com',
            'whatsapp.com',
            'wa.me',
            't.me',
            'telegram.org',
        ];

        foreach ($socialDomains as $social) {
            if ($this->hostMatches($host, $social)) {
                return ['type' => 'social', 'source' => $host];
            }
        }

        return ['type' => 'referral', 'source' => $host];
    }

    private function hostMatches(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.' . $domain);
    }

    protected function getDeviceType(): string
    {
        if ($this->agent->isTablet()) {
            return 'tablet';
        }

        if ($this->agent->isMobile()) {
            return 'mobile';
        }

        return 'desktop';
    }

    private function isDuplicateEntry(QueryException $e): bool
    {
        return (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062) // MySQL
            || in_array((string) $e->getCode(), ['23000', '23505'], true);   // generic / PostgreSQL
    }

    public function makeHash(string $ip, string $ua): string
    {
        return hash('sha256', $ip . $ua);
    }

    /**
     * সব related cache key একসাথে clear করে।
     */
    public function bustVisitorCache(string $hash): void
    {
        Cache::forget("visitor:{$hash}");
        Cache::forget("visitor:active:{$hash}");
        Cache::forget("visitor_v3_{$hash}");
    }

    /**
     * PWA mode: শুধু header/field সত্যিই থাকলে true/false বলে। না থাকলে false ধরে নেয়।
     */
    public function resolveIsPwa(Request $request): bool
    {
        return $request->header('X-App-Mode') === 'standalone'
            || $request->boolean('is_pwa');
    }

    // Legacy
    public function trackRequest(Request $request): void
    {
        $this->dispatchTracking($request);
    }
}