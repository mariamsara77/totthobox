<?php

namespace App\Services\AiDetection\Layers;

use App\Services\AiDetection\TextProfile;
use Illuminate\Support\Facades\Http;

class OllamaLayer implements Layer
{
    public function key(): string
    {
        return 'ollama';
    }

    public function label(): string
    {
        return 'AI মডেল বিশ্লেষণ';
    }

    public function analyze(TextProfile $p): array
    {
        $cfg = config('ai_detection.ollama');

        if (! ($cfg['enabled'] ?? false)) {
            return $this->skip('Ollama বন্ধ আছে');
        }

        try {
            $chunks = $this->sample($p->text, (int) $cfg['sample_chunks'], (int) $cfg['chunk_chars']);
            $translated = false;

            if ($p->bengaliRatio > 0.3 && ! empty($cfg['translate_bangla'])) {
                $chunks = array_map(fn($c) => $this->translate($c), $chunks);
                $translated = true;
            }

            $joined = trim(implode("\n\n", array_filter($chunks)));
            $letters = (int) preg_match_all('/\p{L}/u', $joined);
            $bn = (int) preg_match_all('/\p{Bengali}/u', $joined);

            if (mb_strlen($joined) < 200 || ($translated && $letters && $bn / $letters > 0.2)) {
                return $this->skip('অনুবাদ ব্যর্থ, তাই LLM বাদ');
            }

            $res = $this->classify($joined);
        } catch (\Throwable $e) {
            return $this->skip('Ollama error: ' . mb_substr($e->getMessage(), 0, 150));
        }

        if ($res === null) {
            return $this->skip('LLM-এর উত্তর পার্স করা যায়নি');
        }

        return [
            'score'   => $res['prob'],
            'metrics' => ['model' => $cfg['model'], 'translated_to_en' => $translated],
            'notes'   => $res['signals'],
        ];
    }

    private function classify(string $text): ?array
    {
        $system = 'You are a strict forensic text analyst. Decide whether the text was written by a large language model or by a human. '
            . 'Consider generic filler, over-balanced structure, hedging, missing concrete specifics (names, numbers, personal experience, local detail), '
            . 'repetitive transitions and uniform tone. Return ONLY JSON: {"ai_probability": <integer 0-100>, "signals": ["short reason", "max 4 items"]}. '
            . 'Be conservative: if unsure, stay between 30 and 60.';

        $out = $this->chat($system, "TEXT:\n" . $text, true);
        $j = json_decode($out, true);

        if (! is_array($j) || ! isset($j['ai_probability']) || ! is_numeric($j['ai_probability'])) {
            return null;
        }

        return [
            'prob'    => max(0, min(100, (float) $j['ai_probability'])),
            'signals' => array_slice(array_map('strval', (array) ($j['signals'] ?? [])), 0, 4),
        ];
    }

    private function translate(string $text): string
    {
        return $this->chat(
            "Translate the user's Bengali text into plain English. Stay as close as possible to the original meaning and sentence structure. Output only the translation.",
            $text
        );
    }

    private function chat(string $system, string $user, bool $json = false): string
    {
        $cfg = config('ai_detection.ollama');

        $payload = [
            'model'      => $cfg['model'],
            'stream'     => false,
            'keep_alive' => '10m',
            'messages'   => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'options'    => ['temperature' => 0, 'num_ctx' => (int) $cfg['num_ctx']],
        ];

        if ($json) {
            $payload['format'] = 'json';
        }

        $r = Http::baseUrl(rtrim($cfg['url'], '/'))
            ->timeout((int) $cfg['timeout'])
            ->acceptJson()
            ->post('/api/chat', $payload)
            ->throw();

        return trim((string) $r->json('message.content'));
    }

    /** shuru, majhkhan, shesh theke chunk nei */
    private function sample(string $text, int $n, int $len): array
    {
        $total = mb_strlen($text);
        if ($total <= $n * $len) {
            return [$text];
        }

        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $start = $n > 1 ? (int) (($total - $len) * $i / ($n - 1)) : 0;
            $out[] = mb_substr($text, $start, $len);
        }

        return $out;
    }

    private function skip(string $why): array
    {
        return ['score' => null, 'metrics' => [], 'notes' => [$why]];
    }
}