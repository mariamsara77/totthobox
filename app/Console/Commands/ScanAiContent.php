<?php

namespace App\Console\Commands;

use App\Jobs\ScanContentForAi;
use App\Services\AiDetection\AiContentScanner;
use Illuminate\Console\Command;

class ScanAiContent extends Command
{
    protected $signature = 'ai:scan
        {model? : Model class ba short nam (e.g. IntroBd)}
        {--force : content unchanged hole-o abar scan}
        {--sync : queue chhara ekhoni chalao}
        {--dry : scan korbe kintu status bodlabe na}
        {--limit=0 : prottek model theke koto ta}';

    protected $description = 'Content AI-detection scan chalay';

    public function handle(AiContentScanner $scanner): int
    {
        $allow = $this->option('dry') ? false : null;
        $limit = (int) $this->option('limit');
        $force = (bool) $this->option('force');
        $sync  = (bool) $this->option('sync');

        foreach ($this->resolveModels() as $class) {
            if (! class_exists($class)) {
                $this->warn("{$class} paoa jayni, skip");
                continue;
            }

            $this->info("== {$class}");
            $done = 0;

            $class::query()->chunkById(100, function ($rows) use ($class, $scanner, $allow, $limit, $force, $sync, &$done) {
                foreach ($rows as $m) {
                    if ($limit && $done >= $limit) {
                        return false;
                    }

                    if ($sync) {
                        try {
                            $r = $scanner->scan($m, $force, $allow);
                            $this->line("#{$m->getKey()} score=" . ($r?->score ?? '-') . ' ' . ($r?->verdict ?? ''));
                        } catch (\Throwable $e) {
                            $this->error("#{$m->getKey()} failed: " . $e->getMessage());
                        }
                    } else {
                        ScanContentForAi::dispatch($class, (string) $m->getKey(), $force, $allow);
                    }

                    $done++;
                }
            });

            $this->info("{$done} ta " . ($sync ? 'scan hoyeche' : 'queue-te gese'));
        }

        return self::SUCCESS;
    }

    private function resolveModels(): array
    {
        $all = array_keys(config('ai_detection.models', []));
        $arg = $this->argument('model');

        if (! $arg) {
            return $all;
        }

        return array_values(array_filter($all, fn($c) => $c === $arg || class_basename($c) === $arg));
    }
}