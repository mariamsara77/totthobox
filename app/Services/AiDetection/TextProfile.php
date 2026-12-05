<?php

namespace App\Services\AiDetection;

final class TextProfile
{
    public array $paragraphs = [];
    public array $sentences = [];
    public array $words = [];
    public int $wordCount = 0;
    public float $bengaliRatio = 0.0;

    private function __construct(public readonly string $raw, public readonly string $text) {}

    public static function make(string $raw): self
    {
        $p = new self($raw, self::clean($raw));

        $p->paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n{2,}/u', $p->text) ?: [])));
        $p->sentences  = array_values(array_filter(
            array_map('trim', preg_split('/(?<=[।!?\.])\s+|\n+/u', $p->text) ?: []),
            fn($s) => mb_strlen($s) > 3
        ));

        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower($p->text), $m);
        $p->words     = $m[0];
        $p->wordCount = count($p->words);

        $letters = (int) preg_match_all('/\p{L}/u', $p->text);
        $bn      = (int) preg_match_all('/\p{Bengali}/u', $p->text);
        $p->bengaliRatio = $letters ? $bn / $letters : 0.0;

        return $p;
    }

    public static function clean(string $raw): string
    {
        $t = preg_replace('#<(pre|code|script|style)\b[^>]*>.*?</\1>#isu', ' ', $raw) ?? $raw;
        $t = preg_replace('#</(p|div|h[1-6]|blockquote|section|article|table)>#iu', "\n\n", $t) ?? $t;
        $t = preg_replace('#</(li|tr)>|<br\s*/?>#iu', "\n", $t) ?? $t;
$t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$t = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $t) ?? $t;
$t = preg_replace('/[ \t\x{00A0}]+/u', ' ', $t) ?? $t;
$t = preg_replace('/\n +/', "\n", $t) ?? $t;
$t = preg_replace('/\n{3,}/', "\n\n", $t) ?? $t;

return trim($t);
}

public static function wordCountOf(string $s): int
{
return count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

/** coefficient of variation */
public static function cv(array $n): float
{
$c = count($n);
if ($c < 2) { return 0.0; } $mean=array_sum($n) / $c; if ($mean==0) { return 0.0; } $v=0.0; foreach ($n as $x) { $v
    +=($x - $mean) ** 2; } return sqrt($v / $c) / $mean; } /** $human te 0, $ai te 100, majhe linear */ public static
    function scale(float $v, float $human, float $ai): float { if ($human==$ai) { return 0.0; } return max(0.0, min(1.0,
    ($v - $human) / ($ai - $human))) * 100; } }