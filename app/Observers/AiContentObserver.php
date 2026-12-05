<?php

namespace App\Observers;

use App\Jobs\ScanContentForAi;
use Illuminate\Database\Eloquent\Model;

class AiContentObserver
{
    public bool $afterCommit = true;

    public function saved(Model $model): void
    {
        $cfg = config('ai_detection.models.' . $model::class);

        if (! $cfg || ! config('ai_detection.enabled') || ! config('ai_detection.observe')) {
            return;
        }

        // status/is_published bodlale (amader nijer action-o) abar scan hobe na
        if ($model->wasRecentlyCreated || $model->wasChanged($cfg['fields'])) {
            ScanContentForAi::dispatch($model::class, (string) $model->getKey())
                ->delay(now()->addSeconds(20));
        }
    }
}