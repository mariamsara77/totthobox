<?php

namespace App\Providers;

use App\Listeners\LogWebPushFailure;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use NotificationChannels\WebPush\Events\NotificationSendingFailed;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pulse Access Gate
        Gate::define('viewPulse', fn(User $user) => $user->id === 1);

        Event::listen(NotificationSendingFailed::class, LogWebPushFailure::class);

        // Eloquent Strict Mode (Only for Non-Production)
        $this->configureEloquent();

        $this->configureRateLimiters();
    }

    /**
     * Configure named API rate limiters.
     */
    /**
     * Configure named API rate limiters.
     */
    private function configureRateLimiters(): void
    {
        RateLimiter::for('ai-api', function (Request $request) {
            $user = $request->user('sanctum') ?? $request->user();
            $visitorKey = $request->header('X-Visitor-Id')
                ?: $request->query('visitor_id')
                ?: $request->input('visitor_id')
                ?: $request->ip();

            return [
                Limit::perMinute($user ? 60 : 30)->by(
                    $user ? 'ai-user:' . $user->id : 'ai-visitor:' . $visitorKey
                ),
                Limit::perMinute(600)->by('ai-ip:' . $request->ip()), // CGNAT safety net
            ];
        });

        RateLimiter::for('tracking', function (Request $request) {
            $visitorKey = $request->header('X-Visitor-Id') ?: $request->input('visitor_id') ?: $request->ip();

            return [
                Limit::perMinute(120)->by('trk:' . $visitorKey),     // per visitor
                Limit::perMinute(1500)->by('trk-ip:' . $request->ip()), // CGNAT safety net
            ];
        });

        RateLimiter::for('social-auth', function (Request $request) {
            return Limit::perMinute(10)->by('social-auth:' . $request->ip());
        });

        RateLimiter::for('global-search', function (Request $request) {
            $user = $request->user('sanctum') ?? $request->user();

            return Limit::perMinute(60)->by(
                $user ? 'search-user:' . $user->id : 'search-ip:' . $request->ip()
            );
        });

        RateLimiter::for('app-download', function (Request $request) {
            $user = $request->user('sanctum') ?? $request->user();

            return Limit::perMinute(30)->by(
                $user ? 'download-user:' . $user->id : 'download-ip:' . $request->ip()
            );
        });
    }

    /**
     * Configure Eloquent behavior for development.
     */
    private function configureEloquent(): void
    {
        if (! $this->app->isProduction()) {
            // Model::preventLazyLoading();
            Model::preventSilentlyDiscardingAttributes();
            Model::preventAccessingMissingAttributes();
        }
    }
}