<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;

class StructureLayer implements Layer
{
    public function key(): string
    {
        return 'structure';
    }

    public function label(): string
    {
        return 'কাঠামো';
    }

    public function analyze(TextProfile $p): array
    {
        $raw = $p->raw;
        $heads = (int) preg_match_all('#<h[2-4]\b#i', $raw) + (int) preg_match_all('/^#{2,4}\s/m', $raw);

        if ($heads < 2) {
            return ['score' => null, 'metrics' => [], 'notes' => []];
        }

        $pts = 0;
        $notes = [];

        if (preg_match('#<h[1-6][^>]*>\s*(উপসংহার|শেষ কথা|শেষকথা|সারসংক্ষেপ|পরিশেষে|conclusion|final thoughts|key takeaways)#iu', $raw)) {
            $pts += 25;
            $notes[] = 'ক্লাসিক "উপসংহার/Conclusion" সেকশন';
        }

        $bold = (int) preg_match_all('#<li[^>]*>\s*<(strong|b)>[^<]{2,60}</\1>#iu', $raw);
        if ($bold >= 4) {
            $pts += 25;
            $notes[] = "বোল্ড-লিড বুলেট প্যাটার্ন ({$bold} টি)";
        }

        $density = $heads / max(1, $p->wordCount / 100);
        if ($density > 0.8) {
            $pts += 20;
            $notes[] = 'অতিরিক্ত heading ঘনত্ব';
        }

        if (preg_match('#(প্রায়শই জিজ্ঞাসিত|সাধারণ জিজ্ঞাসা|faq|frequently asked)#iu', $raw)) {
            $pts += 10;
            $notes[] = 'FAQ সেকশন';
        }

        $sections = preg_split('#<h[2-4][^>]*>.*?</h[2-4]>#isu', $raw) ?: [];
        $sizes = array_values(array_filter(array_map(
            fn($s) => TextProfile::wordCountOf(strip_tags($s)),
            $sections
        )));
        if (count($sizes) >= 4 && TextProfile::cv($sizes) < 0.25) {
            $pts += 30;
            $notes[] = 'সব সেকশনের দৈর্ঘ্য প্রায় সমান';
        }

        return ['score' => min(100, $pts), 'metrics' => ['headings' => $heads], 'notes' => $notes];
    }
}