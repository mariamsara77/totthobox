<?php

namespace App\Services\AiDetection;

use App\Services\AiDetection\Layers\Layer;
use App\Services\AiDetection\Layers\OllamaLayer;
use App\Services\AiDetection\Layers\PhraseLayer;
use App\Services\AiDetection\Layers\RepetitionLayer;
use App\Services\AiDetection\Layers\StructureLayer;
use App\Services\AiDetection\Layers\StylometryLayer;

class AiContentDetector
{
    /** @var Layer[] */
    private array $local;

    private Layer $llm;

    public function __construct()
    {
        $this->local = [new StylometryLayer, new RepetitionLayer, new PhraseLayer, new StructureLayer];
        $this->llm = new OllamaLayer;
    }

    /**
     * @return array{score: int|null, verdict: string, layers: array, word_count: int, language: string}
     */
    public function analyze(string $raw, bool $useLlm = true): array
    {
        $raw = mb_substr($raw, 0, (int) config('ai_detection.analyze_max_chars', 60000));
        $p = TextProfile::make($raw);

        $base = [
            'word_count' => $p->wordCount,
            'language'   => $p->bengaliRatio > 0.5 ? 'bn' : ($p->bengaliRatio > 0.1 ? 'mixed' : 'other'),
        ];

        if ($p->wordCount < (int) config('ai_detection.min_words', 60)) {
            return $base + ['score' => null, 'verdict' => 'too_short', 'layers' => []];
        }

        $layers = array_map(fn(Layer $l) => $this->run($l, $p), $this->local);

        // Layer by layer: sosta layer age; Ollama shudhu sandehjonok hole
        $localScore = $this->combine($layers);
        $gate = (float) config('ai_detection.llm_gate', 30);

        if ($useLlm && $localScore !== null && $localScore >= $gate) {
            $layers[] = $this->run($this->llm, $p);
        } else {
            $layers[] = [
                'key'     => 'ollama',
                'label'   => $this->llm->label(),
                'score'   => null,
                'weight'  => $this->weight('ollama'),
                'metrics' => [],
                'notes'   => [$useLlm ? 'লোকাল স্কোর কম, LLM লাগেনি' : 'এই চেকে LLM বন্ধ'],
            ];
        }

        $score = $this->combine($layers) ?? 0.0;

        foreach ($layers as $l) {
            if ($l['key'] === 'phrases' && ! empty($l['metrics']['leak'])) {
                $score = max($score, 90);
            }
        }

        $score = (int) round($score);
        $t = config('ai_detection.thresholds');

        $verdict = $score >= $t['action'] ? 'ai' : ($score >= $t['review'] ? 'mixed' : 'human');

        return $base + ['score' => $score, 'verdict' => $verdict, 'layers' => $layers];
    }

    private function run(Layer $layer, TextProfile $p): array
    {
        $r = $layer->analyze($p);

        return [
            'key'     => $layer->key(),
            'label'   => $layer->label(),
            'score'   => $r['score'] === null ? null : round($r['score'], 1),
            'weight'  => $this->weight($layer->key()),
            'metrics' => $r['metrics'],
            'notes'   => $r['notes'],
        ];
    }

    private function combine(array $layers): ?float
    {
        $sum = $w = 0.0;
        foreach ($layers as $l) {
            if ($l['score'] !== null) {
                $sum += $l['score'] * $l['weight'];
                $w += $l['weight'];
            }
        }

        return $w > 0 ? $sum / $w : null;
    }

    private function weight(string $key): float
    {
        return (float) config("ai_detection.weights.$key", 0.1);
    }
}