<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ModelList extends Command
{
    protected $signature = 'model:list';
    protected $description = 'List all models in the application';

    public function handle()
    {
        $models = collect(File::allFiles(app_path('Models')))
            ->map(fn($file) => [$file->getFilenameWithoutExtension()]);

        $this->table(['Model Name'], $models);
    }
}