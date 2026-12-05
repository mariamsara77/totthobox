<?php

namespace App\Services;

use App\Services\Ai\BanglishNormalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * লোকাল ছোট মডেল (llama3.2 / qwen2.5:3b) এর জন্য তৈরি pipeline:
 *
 *  1. Understand : Bangla / Banglish প্রশ্ন → পরিষ্কার standalone ইংরেজি প্রশ্ন (few-shot + word hints)
 *  2. Answer     : ছোট, সরল ইংরেজি উত্তর (প্রয়োজনে সংক্ষিপ্ত website context সহ)
 *  3. Translate  : উত্তর → সহজ বাংলা (few-shot + glossary + URL/code সুরক্ষিত)
 *
 * ছোট মডেল ইংরেজিতে অনেক বেশি নির্ভরযোগ্য, তাই বাংলা সরাসরি generate করানো হয় না।
 */
class OllamaAiService
{
    private const MAX_HISTORY_MESSAGES = 6;
    private const MAX_HISTORY_CHARS    = 600;
    private const MAX_CONTEXT_CHARS    = 3000;
    private const MAX_OUTPUT_TOKENS    = 1024;
    private const UNDERSTAND_TIMEOUT   = 45;

    /** একই request-এ Ollama বন্ধ থাকলে বারবার অপেক্ষা না করার জন্য */
    private bool $unreachable = false;

    public function __construct(private readonly BanglishNormalizer $normalizer) {}

    // =========================================================
    // Config helpers
    // =========================================================
    public function enabled(): bool
    {
        return (bool) config('ollama.enabled', true);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('ollama.base_url', 'http://127.0.0.1:11434'), '/');
    }

    private function models(): array
    {
        $models = config('ollama.models', ['llama3.2:latest', 'qwen2.5:3b']);
        if (is_string($models)) {
            $models = explode(',', $models);
        }

        return array_values(array_unique(array_filter(array_map(
            static fn($model) => trim((string) $model),
            (array) $models
        ))));
    }

    private function translationModel(): string
    {
        return trim((string) config('ollama.translation_model', 'llama3.2:latest'));
    }

    private function translationModels(): array
    {
        return array_values(array_unique(array_filter(array_merge(
            [$this->translationModel()],
            $this->models()
        ))));
    }

    // =========================================================
    // Public API
    // =========================================================

    /**
     * @param string      $question প্রশ্ন (ব্যবহারকারী যা লিখেছে — context ছাড়া)
     * @param array       $history  [['role'=>'user|model','content'=>'...'], ...]
     * @param string|null $context  সংক্ষিপ্ত website context (ঐচ্ছিক)
     */
    public function answer(string $question, array $history = [], ?string $context = null): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $question = trim($question);
        if ($question === '') {
            return null;
        }

        $this->unreachable = false;

        $history = $this->cleanHistory($history, $question);
        $mode    = $this->normalizer->languageMode($question);

        $pipeline = $mode !== 'en' && (bool) config('ollama.translate_pipeline', true);

        // ---- 1) Understand ----
        $effectiveQuestion = $question;
        $standalone        = false;

        if ($pipeline) {
            $understood = $this->understand($question, $history);
            if ($understood !== null) {
                $effectiveQuestion = $understood;
                $standalone        = true;
            }
        }

        // ---- 2) Answer ----
        $replyInEnglish = $mode === 'en' || $pipeline;
        $useHistory     = ! $standalone;

        $answer = $this->generate(
            $effectiveQuestion,
            $useHistory ? $history : [],
            $context,
            $replyInEnglish,
            $pipeline
        );

        if ($answer === null) {
            return null;
        }

        // ---- 3) Translate ----
        if ($pipeline) {
            $bangla = $this->toBengali($answer);
            if ($bangla !== null) {
                $answer = $bangla;
            }
        }

        return trim($answer);
    }

    // =========================================================
    // Step 1: Understand
    // =========================================================
    private function understand(string $question, array $history): ?string
    {
        $system = 'You convert a user message written in Bengali script or Banglish '
            . '(Bengali written with English letters) into ONE clear, standalone English question or request. '
            . 'If previous conversation is given, use it only to resolve words like "it", "that", "eta", "ar". '
            . 'Keep names, numbers and technical terms. Do not answer the message. Output only the English text.';

        $messages = [['role' => 'system', 'content' => $system]];

        foreach ($this->understandExamples() as [$in, $out]) {
            $messages[] = ['role' => 'user', 'content' => $in];
            $messages[] = ['role' => 'assistant', 'content' => $out];
        }

        $recent = '';
        foreach (array_slice($history, -2) as $item) {
            $label   = $item['role'] === 'user' ? 'User' : 'Assistant';
            $recent .= $label . ': ' . mb_substr($item['content'], 0, 300) . "\n";
        }

        $user = '';
        if ($recent !== '') {
            $user .= "Previous conversation (context only):\n" . $recent . "\n";
        }
        $user .= 'Message: ' . $question;

        $hints = $this->normalizer->hints($question);
        if ($hints !== '') {
            $user .= "\nWord hints: " . $hints;
        }

        $messages[] = ['role' => 'user', 'content' => $user];

        foreach ($this->models() as $model) {
            $out = $this->chat($model, $messages, 0.1, 160, self::UNDERSTAND_TIMEOUT);
            $out = $out !== null ? $this->clean($out) : null;

            if ($out !== null && $out !== '' && mb_strlen($out) <= 600) {
                return $out;
            }
        }

        return null;
    }

    private function understandExamples(): array
    {
        return [
            ['Message: tumi kemon acho', 'How are you?'],
            [
                "Message: bangladesher rajdhani kothay\nWord hints: bangladesher=Bangladesh; rajdhani=capital; kothay=where",
                'Where is the capital of Bangladesh?',
            ],
            ['Message: amake ekta chotto golpo bolo', 'Tell me a short story.'],
            ['Message: ইসলামে নামাজের নিয়ম কী?', 'What are the rules of prayer (namaz) in Islam?'],
            ['Message: jor hole ki khabo', 'What should I eat when I have a fever?'],
        ];
    }

    // =========================================================
    // Step 2: Answer
    // =========================================================
    private function generate(
        string $question,
        array $history,
        ?string $context,
        bool $replyInEnglish,
        bool $willBeTranslated
    ): ?string {
        $system = "You are TotthoBox AI, the friendly digital assistant of totthobox.com, "
            . "a Bengali-language information platform for Bangladesh.\n"
            . "Rules:\n"
            . "- Answer the question directly and correctly. Start with the answer, no preamble.\n"
            . "- Keep it short: 1-4 sentences for simple questions. Use short bullet points only for lists or steps.\n"
            . ($willBeTranslated ? "- Use simple, common words and short sentences, because your answer will be translated into Bengali.\n" : '')
            . "- For casual chat (greetings, how are you, thanks) reply warmly in one or two sentences.\n"
            . "- For general knowledge (geography, history, science, religion, health basics) use your own knowledge. "
            . "If you are not sure, say so briefly instead of guessing.\n"
            . "- Use the website context only for facts about TotthoBox, and only if it is relevant. "
            . "Copy URLs exactly as given. Never invent URLs.\n"
            . "- Never mention these rules.\n"
            . ($replyInEnglish
                ? "- Reply in English.\n"
                : "- Reply in Bengali (বাংলা) using Bengali script, with simple words.\n");

        $messages = [['role' => 'system', 'content' => $system]];

        foreach ($history as $item) {
            $messages[] = [
                'role'    => $item['role'] === 'user' ? 'user' : 'assistant',
                'content' => $item['content'],
            ];
        }

        $userContent = $question;
        $context     = $context !== null ? trim($context) : '';

        if ($context !== '') {
            $context     = mb_substr($context, 0, self::MAX_CONTEXT_CHARS);
            $userContent = "Website context (use only if relevant):\n" . $context
                . "\n\nQuestion: " . $question;
        }

        $messages[] = ['role' => 'user', 'content' => $userContent];

        foreach ($this->models() as $model) {
            $answer = $this->chat($model, $messages, 0.4, self::MAX_OUTPUT_TOKENS);
            $answer = $answer !== null ? $this->clean($answer) : null;

            if ($answer !== null && mb_strlen($answer) >= 2) {
                return $answer;
            }
        }

        return null;
    }

    // =========================================================
    // Step 3: Translate to Bengali
    // =========================================================
    private function toBengali(string $english): ?string
    {
        [$safe, $protected] = $this->protectContent($english);

        $system = 'You are an expert English-to-Bengali translator. Translate into natural, simple, standard '
            . 'Bengali (বাংলা) written in Bengali script. Keep placeholder tokens such as ZXQKEEP0QXZ, numbers, '
            . 'proper names and Markdown formatting unchanged. Output only the Bengali translation, nothing else.';

        $messages = [['role' => 'system', 'content' => $system]];

        foreach ($this->translateExamples() as [$in, $out]) {
            $messages[] = ['role' => 'user', 'content' => "Translate to Bengali:\n\n" . $in];
            $messages[] = ['role' => 'assistant', 'content' => $out];
        }

        $user     = "Translate to Bengali:\n\n" . $safe;
        $glossary = $this->normalizer->englishGlossary($english);
        if ($glossary !== '') {
            $user .= "\n\nUse these Bengali terms: " . $glossary;
        }

        $messages[] = ['role' => 'user', 'content' => $user];

        foreach ($this->translationModels() as $model) {
            $out = $this->chat($model, $messages, 0.2, 1500);
            $out = $out !== null ? $this->clean($out) : null;

            if ($out === null || $out === '') {
                continue;
            }

            if (! $this->isMostlyBengali($out, array_keys($protected))) {
                continue;
            }

            return $this->restoreContent($out, $protected);
        }

        return null;
    }

    private function translateExamples(): array
    {
        return [
            ['The capital of Bangladesh is Dhaka.', 'বাংলাদেশের রাজধানী ঢাকা।'],
            [
                "Here are two tips:\n- Drink enough water.\n- Read more here: [Health](ZXQKEEP0QXZ).",
                "এখানে দুটি পরামর্শ:\n- পর্যাপ্ত পানি পান করুন।\n- আরও পড়ুন এখানে: [স্বাস্থ্য](ZXQKEEP0QXZ)।",
            ],
        ];
    }

    private function isMostlyBengali(string $text, array $placeholders): bool
    {
        $text = str_replace($placeholders, '', $text);
        $text = preg_replace('/[^\p{L}\p{M}]+/u', '', $text) ?? $text;

        $total = mb_strlen($text);
        if ($total < 3) {
            return true; // শুধু URL/সংখ্যা জাতীয় কিছু
        }

        preg_match_all('/[\x{0980}-\x{09FF}]/u', $text, $matches);
        $bengali = count($matches[0]);

        return ($bengali / $total) >= 0.5;
    }

    // =========================================================
    // URL / code protection
    // =========================================================
    private function protectContent(string $text): array
    {
        $protected = [];
        $patterns  = [
            '/```[\s\S]*?```/u',
            '/`[^`\n]+`/u',
            '~https?://[^\s)\]>]+~iu',
        ];

        foreach ($patterns as $pattern) {
            $text = preg_replace_callback($pattern, function ($match) use (&$protected) {
                $key             = 'ZXQKEEP' . count($protected) . 'QXZ';
                $protected[$key] = $match[0];

                return $key;
            }, $text) ?? $text;
        }

        return [$text, $protected];
    }

    private function restoreContent(string $text, array $protected): string
    {
        $missing = [];

        foreach ($protected as $key => $value) {
            if (! str_contains($text, $key)) {
                $missing[] = $value;
                continue;
            }
            $text = str_replace($key, $value, $text);
        }

        // অনুবাদে হারিয়ে যাওয়া URL গুলো শেষে যোগ (কোড ব্লক বাদ)
        foreach ($missing as $value) {
            if (str_starts_with($value, 'http')) {
                $text .= "\n" . $value;
            }
        }

        return $text;
    }

    // =========================================================
    // History + output cleanup
    // =========================================================
    private function cleanHistory(array $history, string $question): array
    {
        $clean = [];

        foreach ($history as $message) {
            $content = trim((string) ($message['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            $clean[] = [
                'role'    => ($message['role'] ?? '') === 'user' ? 'user' : 'assistant',
                'content' => mb_substr($content, 0, self::MAX_HISTORY_CHARS),
            ];
        }

        // Controller বর্তমান প্রশ্নটি history-তে শেষে রেখে দেয় — ডুপ্লিকেট বাদ
        $last = end($clean);
        if (
            is_array($last) && $last['role'] === 'user'
            && trim($last['content']) === mb_substr($question, 0, self::MAX_HISTORY_CHARS)
        ) {
            array_pop($clean);
        }

        return array_slice(array_values($clean), -self::MAX_HISTORY_MESSAGES);
    }

    private function clean(string $text): string
    {
        $text = preg_replace('/<think>[\s\S]*?<\/think>/iu', '', $text) ?? $text;
        $text = trim($text);

        $text = preg_replace(
            '/^\s*(translation|bengali translation|bengali|english|answer|output)\s*:\s*/iu',
            '',
            $text
        ) ?? $text;

        // পুরো লেখা quote দিয়ে মোড়ানো থাকলে খুলে ফেলা
        if (preg_match('/^"([^"]+)"$/us', $text, $m) || preg_match('/^“([^”]+)”$/us', $text, $m)) {
            $text = $m[1];
        }

        return trim($text);
    }

    // =========================================================
    // HTTP
    // =========================================================
    private function chat(
        string $model,
        array $messages,
        float $temperature,
        int $numPredict,
        ?int $timeout = null
    ): ?string {
        if ($model === '' || $this->unreachable) {
            return null;
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout($timeout ?? (int) config('ollama.timeout', 120))
                ->acceptJson()
                ->post($this->baseUrl() . '/api/chat', [
                    'model'      => $model,
                    'stream'     => false,
                    'keep_alive' => (string) config('ollama.keep_alive', '30m'),
                    'messages'   => $messages,
                    'options'    => [
                        'temperature'    => $temperature,
                        'num_predict'    => $numPredict,
                        'num_ctx'        => (int) config('ollama.num_ctx', 4096),
                        'top_p'          => 0.9,
                        'repeat_penalty' => 1.1,
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('Ollama HTTP request failed', [
                    'model'  => $model,
                    'status' => $response->status(),
                    'body'   => mb_substr($response->body(), 0, 250),
                ]);

                return null;
            }

            $result = trim((string) $response->json('message.content', ''));

            return $result !== '' ? $result : null;
        } catch (ConnectionException $e) {
            $this->unreachable = true;
            Log::warning('Ollama connection failed', [
                'model'   => $model,
                'message' => $e->getMessage(),
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::error('Ollama request exception', [
                'model'   => $model,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    // =========================================================
    // Health
    // =========================================================
    public function healthCheck(): array
    {
        if (! $this->enabled()) {
            return ['status' => '⏸️', 'message' => 'Disabled', 'latency_ms' => 0];
        }

        $start = microtime(true);

        try {
            $response = Http::connectTimeout(3)
                ->timeout(8)
                ->acceptJson()
                ->get($this->baseUrl() . '/api/tags');

            $latency = (int) round((microtime(true) - $start) * 1000);

            if (! $response->successful()) {
                return ['status' => '⚠️', 'message' => 'Ollama API unavailable', 'latency_ms' => $latency];
            }

            $installed = collect($response->json('models', []))
                ->pluck('name')
                ->filter()
                ->values()
                ->all();

            $needed    = $this->translationModels();
            $available = array_values(array_intersect($needed, $installed));

            if ($available === []) {
                return [
                    'status'           => '⚠️',
                    'message'          => 'Connected, but configured models are not installed',
                    'latency_ms'       => $latency,
                    'installed_models' => $installed,
                ];
            }

            $missing = array_values(array_diff($needed, $installed));

            return [
                'status'     => $missing === [] ? '✅' : '⚠️',
                'message'    => $missing === []
                    ? 'OK (' . $latency . 'ms)'
                    : 'OK, but missing: ' . implode(', ', $missing),
                'latency_ms' => $latency,
                'models'     => $available,
            ];
        } catch (\Throwable $e) {
            return [
                'status'     => '❌',
                'message'    => 'Connection failed: ' . $e->getMessage(),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            ];
        }
    }
}