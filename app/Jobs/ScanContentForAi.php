<?php

namespace App\Jobs;

use App\Services\AiDetection\AiContentScanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ScanContentForAi implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;
    public int $tries = 1;
    public int $uniqueFor = 120;

    public function __construct(
        public string $modelClass,
        public string|int $modelId,
        public bool $force = false,
        public ?bool $allowAction = null,
    ) {
        $this->onQueue(config('ai_detection.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->modelClass . ':' . $this->modelId;
    }

    public function handle(AiContentScanner $scanner): void
    {
        if (! class_exists($this->modelClass)) {
            return;
        }

        $model = ($this->modelClass)::find($this->modelId);

        if ($model) {
            $scanner->scan($model, $this->force, $this->allowAction);
        }
    }
}