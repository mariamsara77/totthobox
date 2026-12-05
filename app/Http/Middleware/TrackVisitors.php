<?php

namespace App\Http\Middleware;

use App\Models\Visitor;
use App\Services\VisitorTrackingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TrackVisitors
{
    public function __construct(
        protected VisitorTrackingService $trackingService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->shouldAttachVisitor($request)) {
            $this->attachVisitorToRequest($request);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // শুধু সফল HTML page load এ page view dispatch হবে
        if ($response->getStatusCode() !== 200) {
            return;
        }

        if (! $this->shouldTrackPageView($request)) {
            return;
        }

        $this->trackingService->dispatchTracking($request);
    }

    /* -----------------------------------------------------------------
     |  PRIVATE HELPERS
     | ----------------------------------------------------------------- */

    /**
     * Visitor request এ attach হবে: tracking/AI API + সব trackable page।
     * (Attach করলেও page view dispatch হয় না — সেটা আলাদা সিদ্ধান্ত।)
     */
    private function shouldAttachVisitor(Request $request): bool
    {
        if ($request->is('api/tracking/*', 'api/ai/*')) {
            return true;
        }

        return $this->shouldTrackPageView($request);
    }

    private function attachVisitorToRequest(Request $request): void
    {
        $hash     = $this->trackingService->resolveHash($request);
        $cacheKey = "visitor:active:{$hash}";

        $visitor = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($hash) {
            return Visitor::where('hash', $hash)->first();
        });

        if (! $visitor instanceof Visitor) {
            return;
        }

        // PWA status শুধু তখনই sync হবে যখন request সত্যিই সেই তথ্য বহন করছে।
        // (header ছাড়া request এ false ধরে নিলে আগের true মুছে যেত)
        if ($request->hasHeader('X-App-Mode') || $request->has('is_pwa')) {
            $isPwaRequest = $this->trackingService->resolveIsPwa($request);

            if ($visitor->is_pwa !== $isPwaRequest) {
                $visitor->update(['is_pwa' => $isPwaRequest]);
                $this->trackingService->bustVisitorCache($hash);
                $visitor->refresh();
            }
        }

        view()->share('currentVisitor', $visitor);
        $request->attributes->set('current_visitor', $visitor);
    }

    /**
     * শুধু real browser HTML page navigation track হবে।
     */
    private function shouldTrackPageView(Request $request): bool
    {
        // Non-GET বা non-HTML
        if (! $request->isMethod('GET') || ! $request->acceptsHtml()) {
            return false;
        }

        // Prefetch / prerender
        if (
            strtolower((string) $request->header('Purpose')) === 'prefetch'
            || $request->header('Sec-Purpose')
            || $request->header('X-Moz') === 'prefetch'
        ) {
            return false;
        }

        // Livewire
        if ($request->header('X-Livewire') || $request->is('livewire/*')) {
            return false;
        }

        // Language switch
        if ($request->is('lang/*')) {
            return false;
        }

        // সব API route
        if ($request->is('api/*')) {
            return false;
        }

        // Admin / debug panels
        if ($request->is('admin/*', 'horizon/*', 'telescope/*', 'nova/*')) {
            return false;
        }

        return true;
    }
}