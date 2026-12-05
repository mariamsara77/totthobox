<?php

return [
    'enabled' => env('OLLAMA_ENABLED', true),

    'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434'),

    // Banglish/বাংলা → English → বাংলা অনুবাদের জন্য (ইচ্ছে হলে qwen2.5:3b দিতে পারো)
    'translation_model' => env('OLLAMA_TRANSLATION_MODEL', 'llama3.2:latest'),

    // বাম থেকে ডানে চেষ্টা করা হবে
    'models' => array_values(array_filter(array_map(
        'trim',
        explode(',', env('OLLAMA_MODELS', 'llama3.2:latest,qwen2.5:3b'))
    ))),

    'timeout' => (int) env('OLLAMA_TIMEOUT', 120),

    // মডেল কত সময় RAM-এ থাকবে (প্রথম রিপ্লাই ধীর হওয়া কমায়)
    'keep_alive' => env('OLLAMA_KEEP_ALIVE', '30m'),

    // Context window — ছোট মডেলের জন্য 4096 যথেষ্ট ও দ্রুত
    'num_ctx' => (int) env('OLLAMA_NUM_CTX', 4096),

    // true = বাংলা/Banglish হলে Understand → Answer → Translate pipeline
    'translate_pipeline' => (bool) env('OLLAMA_TRANSLATE_PIPELINE', true),
];