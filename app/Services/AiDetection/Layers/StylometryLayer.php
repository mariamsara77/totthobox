<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;

class StylometryLayer implements Layer
{
    public function key(): string
    {
        return 'stylometry';
    }

    public function label(): string
    {
        return 'লেখার ধরন';
    }

    public function analyze(TextProfile $p): array
    {
        $scores = $metrics = $notes = [];

        $lens = array_map(fn($s) => TextProfile::wordCountOf($s), $p->sentences);

        if (count($lens) >= 8) {
            $cv = TextProfile::cv($lens);
            $metrics['sentence_length_cv'] = round($cv, 2);
            $s = TextProfile::scale($cv, 0.65, 0.30);
            $scores[] = $s;
            if ($s >= 60) {
                $notes[] = 'বাক্যের দৈর্ঘ্য অস্বাভাবিক রকম সমান';
            }
        }

        if (count($p->paragraphs) >= 5) {
            $pl = array_map(fn($x) => TextProfile::wordCountOf($x), $p->paragraphs);
            $cv = TextProfile::cv($pl);
            $metrics['paragraph_length_cv'] = round($cv, 2);
            $s = TextProfile::scale($cv, 0.60, 0.20);
            $scores[] = $s;
            if ($s >= 60) {
                $notes[] = 'অনুচ্ছেদগুলোর আকার প্রায় একই';
            }
        }

        if (count($p->sentences) >= 10) {
            $starts = [];
            foreach ($p->sentences as $s) {
                $parts = preg_split('/\s+/u', mb_strtolower($s), 2, PREG_SPLIT_NO_EMPTY);
                $w = $parts[0] ?? '';
                $starts[$w] = ($starts[$w] ?? 0) + 1;
            }
            arsort($starts);
            $share = array_sum(array_slice($starts, 0, 3)) / count($p->sentences);
            $metrics['top3_starter_share'] = round($share, 2);
            $s = TextProfile::scale($share, 0.15, 0.45);
            $scores[] = $s;
            if ($s >= 60) {
                $notes[] = 'অনেক বাক্য একই শব্দ দিয়ে শুরু';
            }
        }

        return [
            'score'   => $scores ? array_sum($scores) / count($scores) : null,
            'metrics' => $metrics,
            'notes'   => $notes,
        ];
    }
}