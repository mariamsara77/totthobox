<?php

namespace App\Providers;

use App\Observers\AiContentObserver;
use App\Services\AiDetection\AiContentDetector;
use App\Services\AiDetection\AiContentScanner;
use Illuminate\Support\ServiceProvider;

class AiDetectionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiContentDetector::class);
        $this->app->singleton(AiContentScanner::class);
    }

    public function boot(): void
    {
        if (! config('ai_detection.enabled')) {
            return;
        }

        foreach (array_keys(config('ai_detection.models', [])) as $class) {
            if (class_exists($class)) {
                $class::observe(AiContentObserver::class);
            }
        }
    }
}