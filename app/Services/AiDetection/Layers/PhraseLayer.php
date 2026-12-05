<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;

class PhraseLayer implements Layer
{
    public function key(): string
    {
        return 'phrases';
    }

    public function label(): string
    {
        return 'AI-সুলভ বাক্যাংশ';
    }

    public function analyze(TextProfile $p): array
    {
        $text = mb_strtolower($p->text);
        $hits = [];
        $count = 0;

        foreach (config('ai_detection.phrases.common', []) as $ph) {
            $c = mb_substr_count($text, mb_strtolower($ph));
            if ($c) {
                $hits[$ph] = $c;
                $count += $c;
            }
        }

        $leak = [];
        foreach (config('ai_detection.phrases.leak', []) as $ph) {
            if (mb_strpos($text, mb_strtolower($ph)) !== false) {
                $leak[] = $ph;
            }
        }

        $density = $count / max(1, $p->wordCount) * 1000;
        $score = TextProfile::scale($density, 0.5, 6.0);
        if ($leak) {
            $score = max($score, 95);
        }

        arsort($hits);
        $notes = [];
        if ($hits) {
            $notes[] = 'পাওয়া গেছে: ' . implode(', ', array_slice(array_keys($hits), 0, 6));
        }
        if ($leak) {
            $notes[] = 'সরাসরি AI-উত্তরের চিহ্ন: ' . implode(', ', $leak);
        }

        return [
            'score'   => $score,
            'metrics' => ['per_1000_words' => round($density, 2), 'leak' => (bool) $leak],
            'notes'   => $notes,
        ];
    }
}