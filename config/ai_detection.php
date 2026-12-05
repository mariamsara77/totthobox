<?php

return [
    'enabled'     => env('AI_DETECT_ENABLED', true),

    // content save/update hole auto scan (queue-te)
    'observe'     => env('AI_DETECT_OBSERVE', true),

    // true korle score >= thresholds.action hole auto pending/inactive hobe.
    // prothome false rekhe admin report dekhe threshold thik korun.
    'auto_action' => env('AI_DETECT_AUTO_ACTION', false),

    // Horizon-e ei queue ta listen kora thakte hobe (default = 'default')
    'queue'       => env('AI_DETECT_QUEUE', 'default'),

    'min_words'          => 60,
    'analyze_max_chars'  => 60000,   // lomba content-er upor cap
    'max_chars'          => 20000,   // public tool-e max input

    // score >= action => "ai" (auto pending), >= review => "mixed"
    'thresholds' => ['review' => 50, 'action' => 70],

    // local layer score eta ba beshi hole tobei Ollama call hobe
    'llm_gate' => 30,

    'weights' => [
        'stylometry' => 0.25,
        'repetition' => 0.15,
        'phrases'    => 0.20,
        'structure'  => 0.10,
        'ollama'     => 0.30,
    ],

    'ollama' => [
        'enabled'          => env('OLLAMA_ENABLED', true),
        'url'              => env('OLLAMA_URL', 'http://127.0.0.1:11434'),
        'model'            => env('OLLAMA_MODEL', 'gemma3:4b'),
        'timeout'          => 180,
        'num_ctx'          => 4096,
        'translate_bangla' => env('OLLAMA_TRANSLATE_BN', true),
        'sample_chunks'    => 3,
        'chunk_chars'      => 900,
    ],

    // Public tool (login chhara). Ollama dhire cholay, tai default-e bondho.
    'public' => [
        'use_llm'       => env('AI_DETECT_PUBLIC_LLM', false),
        'cache_minutes' => 60,
    ],

    'admin' => [
        'export_name' => 'ai-content-report',
    ],

    /*
     * Apnar project-er model gulo (repo theke dekhe bosano).
     *  key      : API-te use hoy (/api/v1/creator/ai-risk/{key}/{id})
     *  label    : creator-ke dekhanor Bangla nam
     *  title    : report-e title hisebe kon column
     *  fields   : je column gulo scan hobe
     *  on_flag  : AI dhora porle ei column gulo set hobe. [] = shudhu report, kono status bodlabe na
     *  act_when : shudhu ei obosthay thakle action nibe (already pending/draft ke chhuibe na)
     *
     * Status: apnar model-e status 1 = active, 0 = pending (scopeActive => status=1).
     */
    'models' => [
        \App\Models\IntroBd::class => [
            'key' => 'intro-bd',
            'label' => 'বাংলাদেশ পরিচিতি',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\TourismBd::class => [
            'key' => 'tourism-bd',
            'label' => 'ভ্রমণ',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\HistoryBd::class => [
            'key' => 'history-bd',
            'label' => 'ইতিহাস',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\EstablishmentBd::class => [
            'key' => 'establishment-bd',
            'label' => 'প্রতিষ্ঠান',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\BasicIslam::class => [
            'key' => 'basic-islam',
            'label' => 'ইসলাম',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\BasicHealth::class => [
            'key' => 'basic-health',
            'label' => 'স্বাস্থ্য',
            'title' => 'title',
            'fields' => ['title', 'summary', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\Sign::class => [
            'key' => 'sign',
            'label' => 'চিহ্ন',
            'title' => 'name',
            'fields' => ['name', 'description', 'details', 'others'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\Food::class => [
            'key' => 'food',
            'label' => 'খাবার',
            'title' => 'name_bn',
            'fields' => ['name_bn', 'description'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\Dowa::class => [
            'key' => 'dowa',
            'label' => 'দোয়া',
            'title' => 'bangla_name',
            'fields' => ['bangla_meaning', 'bangla_fojilot', 'others'],
            'on_flag' => ['status' => 0],
            'act_when' => ['status' => [1]],
        ],
        \App\Models\ExcelTutorial::class => [
            'key' => 'excel-tutorial',
            'label' => 'এক্সেল টিউটোরিয়াল',
            'title' => 'title',
            'fields' => ['title', 'description'],
            'on_flag' => ['is_published' => false],
            'act_when' => ['is_published' => [true]],
        ],
        \App\Models\BuySellPost::class => [
            'key' => 'buy-sell',
            'label' => 'ক্রয়-বিক্রয়',
            'title' => 'title',
            'fields' => ['title', 'description', 'note'],
            'on_flag' => ['status' => 'pending'],
            'act_when' => ['status' => ['published']],
        ],
        // শুধু রিপোর্ট (status বদলাবে না) — Person-এ status কলাম নিশ্চিত না থাকায়
        \App\Models\Person::class => [
            'key' => 'person',
            'label' => 'ব্যক্তি',
            'title' => 'name',
            'fields' => ['name', 'bio'],
            'on_flag' => [],
            'act_when' => [],
        ],
    ],

    'phrases' => [
        'common' => [
            'বর্তমান ডিজিটাল যুগে',
            'বর্তমান যুগে',
            'আজকের দ্রুতগতির',
            'উল্লেখ্য যে',
            'উল্লেখ করা প্রয়োজন যে',
            'এটি লক্ষণীয় যে',
            'গুরুত্বপূর্ণ ভূমিকা পালন করে',
            'অপরিহার্য ভূমিকা',
            'সংক্ষেপে বলা যায়',
            'উপসংহারে বলা যায়',
            'পরিশেষে বলা যায়',
            'সামগ্রিকভাবে বলতে গেলে',
            'চলুন জেনে নেই',
            'চলুন জেনে নিই',
            'এই নিবন্ধে আমরা',
            'এই প্রবন্ধে আমরা',
            'বিস্তারিত আলোচনা করব',
            'অসংখ্য সুবিধা',
            'নতুন দিগন্ত উন্মোচন',
            'কোনো সন্দেহ নেই যে',
            'সম্ভাবনার দ্বার',
            "in today's fast-paced world",
            'it is important to note',
            'delve into',
            'plays a crucial role',
            'in conclusion',
            'furthermore',
            'moreover',
            'tapestry',
            'ever-evolving',
            'game-changer',
            'comprehensive guide',
            'unlock the',
            'navigating the',
        ],
        'leak' => [
            'as an ai language model',
            'as a large language model',
            'i cannot fulfill',
            'i hope this helps',
            'certainly! here',
            'sure, here',
            'আমি একটি এআই',
            'একটি ভাষা মডেল হিসেবে',
            'আমি একটি কৃত্রিম বুদ্ধিমত্তা',
        ],
    ],
];