<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;

interface Layer
{
    public function key(): string;

    public function label(): string;

    /** @return array{score: float|null, metrics: array, notes: array} */
    public function analyze(TextProfile $p): array;
}