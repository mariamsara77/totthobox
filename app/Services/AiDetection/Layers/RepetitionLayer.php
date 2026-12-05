<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;

class RepetitionLayer implements Layer
{
    public function key(): string
    {
        return 'repetition';
    }

    public function label(): string
    {
        return 'পুনরাবৃত্তি';
    }

    public function analyze(TextProfile $p): array
    {
        $scores = $metrics = $notes = [];
        $w = $p->words;
        $n = count($w);

        if ($n >= 150) {
            $seen = [];
            for ($i = 0; $i < $n - 2; $i++) {
                $k = $w[$i] . ' ' . $w[$i + 1] . ' ' . $w[$i + 2];
                $seen[$k] = ($seen[$k] ?? 0) + 1;
            }
            $rep = 0;
            foreach ($seen as $c) {
                if ($c > 1) {
                    $rep += $c - 1;
                }
            }
            $ratio = $rep / max(1, $n - 2);
            $metrics['repeated_trigram_ratio'] = round($ratio, 3);
            $s = TextProfile::scale($ratio, 0.01, 0.08);
            $scores[] = $s;
            if ($s >= 60) {
                $notes[] = 'একই শব্দগুচ্ছ বারবার ফিরে আসছে';
            }
        }

        $sets = [];
        foreach (array_slice($p->sentences, 0, 120) as $s) {
            $ws = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($ws) >= 6) {
                $sets[] = array_flip(array_unique($ws));
            }
        }

        $c = count($sets);
        if ($c >= 8) {
            $pairs = 0;
            for ($i = 0; $i < $c; $i++) {
                for ($j = $i + 1; $j < $c; $j++) {
                    $inter = count(array_intersect_key($sets[$i], $sets[$j]));
                    $union = count($sets[$i]) + count($sets[$j]) - $inter;
                    if ($union && $inter / $union > 0.6) {
                        $pairs++;
                    }
                }
            }
            $ratio = $pairs / $c;
            $metrics['near_duplicate_sentence_ratio'] = round($ratio, 3);
            $s = TextProfile::scale($ratio, 0.0, 0.10);
            $scores[] = $s;
            if ($s >= 60) {
                $notes[] = 'প্রায় একই অর্থের বা গঠনের বাক্য একাধিক';
            }
        }

        return [
            'score'   => $scores ? array_sum($scores) / count($scores) : null,
            'metrics' => $metrics,
            'notes'   => $notes,
        ];
    }
}