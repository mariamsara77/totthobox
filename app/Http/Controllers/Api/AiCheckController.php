<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ScanContentForAi;
use App\Models\AiContentReport;
use App\Services\AiDetection\AiContentDetector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AiCheckController extends Controller
{
    private const DISCLAIMER = 'এটি একটি আনুমানিক বিশ্লেষণ, চূড়ান্ত প্রমাণ নয়। কোনো AI ডিটেক্টরই ১০০% নির্ভুল নয়, বিশেষ করে বাংলা লেখায় ভুল ফলাফল আসতে পারে।';

    private const TIPS = [
        'stylometry' => 'ছোট-বড় বাক্য মিশিয়ে, নিজের ভঙ্গিতে লিখুন; সব বাক্য একই ছাঁচে রাখবেন না।',
        'repetition' => 'একই শব্দগুচ্ছ বা প্রায় একই বাক্য বারবার না লিখে প্রতিটি অংশে নতুন তথ্য যোগ করুন।',
        'phrases'    => '"বর্তমান ডিজিটাল যুগে", "উপসংহারে বলা যায়" ধরনের গতানুগতিক বাক্য বাদ দিন।',
        'structure'  => 'সব সেকশন সমান দৈর্ঘ্যের না করে; অপ্রয়োজনীয় FAQ বা "উপসংহার" অংশ বাদ দিন।',
        'ollama'     => 'নিজের অভিজ্ঞতা, নির্দিষ্ট নাম, তারিখ, সংখ্যা ও স্থানীয় তথ্য যোগ করুন।',
    ];

    /* ------------------------------------------------------------------
     |  PUBLIC (login chhara) — text paste kore check
     | ------------------------------------------------------------------ */

    // GET /api/v1/ai-check/info
    public function info(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'min_words'  => (int) config('ai_detection.min_words'),
                'max_chars'  => (int) config('ai_detection.max_chars'),
                'thresholds' => config('ai_detection.thresholds'),
            ],
        ]);
    }

    // POST /api/v1/ai-check   { "text": "..." }
    public function check(Request $request, AiContentDetector $detector): JsonResponse
    {
        $min = (int) config('ai_detection.min_words');
        $max = (int) config('ai_detection.max_chars');

        $data = $request->validate([
            'text' => ['required', 'string', 'min:20', 'max:' . $max],
        ], [
            'text.required' => 'চেক করার জন্য লেখা দিন।',
            'text.max'      => "সর্বোচ্চ {$max} অক্ষর দেওয়া যাবে।",
            'text.min'      => 'লেখা খুব ছোট।',
        ]);

        $useLlm = (bool) config('ai_detection.public.use_llm');
        $key = 'ai_check:' . ($useLlm ? 'l:' : 'n:') . hash('sha256', $data['text']);

        $result = Cache::remember(
            $key,
            now()->addMinutes((int) config('ai_detection.public.cache_minutes', 60)),
            fn() => $detector->analyze($data['text'], $useLlm)
        );

        if ($result['verdict'] === 'too_short') {
            return response()->json([
                'success' => false,
                'message' => "নির্ভরযোগ্য ফলাফলের জন্য কমপক্ষে {$min} শব্দ দিন (আপনি দিয়েছেন {$result['word_count']} শব্দ)।",
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'score'      => $result['score'],
                'verdict'    => $result['verdict'],
                'risk'       => $this->risk($result['score'])[0],
                'risk_label' => $this->risk($result['score'])[1],
                'language'   => $result['language'],
                'word_count' => $result['word_count'],
                'layers'     => $this->publicLayers($result['layers']),
                'tips'       => $this->tips($result['layers']),
                'disclaimer' => self::DISCLAIMER,
            ],
        ]);
    }

    /* ------------------------------------------------------------------
     |  CREATOR (Sanctum login) — nijer content-er AI jhuki
     | ------------------------------------------------------------------ */

    // GET /api/v1/creator/ai-risk?per_page=15&risk=high|medium|low
    public function myRisk(Request $request): JsonResponse
    {
        $user = $request->user();
        $t = config('ai_detection.thresholds');
        $base = $this->creatorQuery($user);

        $summary = [
            'total'   => (clone $base)->count(),
            'high'    => (clone $base)->where('score', '>=', $t['action'])->count(),
            'medium'  => (clone $base)->where('score', '>=', $t['review'])->where('score', '<', $t['action'])->count(),
            'low'     => (clone $base)->where('score', '<', $t['review'])->count(),
            'pending' => (clone $base)->whereNotNull('actioned_at')->count(),
            'avg'     => (int) round((clone $base)->whereNotNull('score')->avg('score') ?? 0),
        ];

        $q = (clone $base)->when($request->query('risk'), function ($q, $risk) use ($t) {
            return match ($risk) {
                'high'   => $q->where('score', '>=', $t['action']),
                'medium' => $q->where('score', '>=', $t['review'])->where('score', '<', $t['action']),
                'low'    => $q->where('score', '<', $t['review']),
                default  => $q,
            };
        })->orderByDesc('score');

        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));
        $page = $q->paginate($perPage);

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'data'    => $page->getCollection()->map(fn($r) => $this->presentReport($r, false))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    // GET /api/v1/creator/ai-risk/{type}/{id}
    public function show(Request $request, string $type, string $id): JsonResponse
    {
        $report = $this->findCreatorReport($request, $type, $id);

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'কনটেন্ট পাওয়া যায়নি।'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->presentReport($report, true)]);
    }

    // POST /api/v1/creator/ai-risk/{type}/{id}/rescan
    public function rescan(Request $request, string $type, string $id): JsonResponse
    {
        $report = $this->findCreatorReport($request, $type, $id);

        if (! $report) {
            return response()->json(['success' => false, 'message' => 'কনটেন্ট পাওয়া যায়নি।'], 404);
        }

        $lock = "ai_rescan:{$request->user()->getKey()}:{$type}:{$id}";
        if (! Cache::add($lock, 1, 60)) {
            return response()->json(['success' => false, 'message' => 'কিছুক্ষণ পর আবার চেষ্টা করুন।'], 429);
        }

        ScanContentForAi::dispatch($report->modelClass(), $report->reportable_id, true);

        return response()->json(['success' => true, 'message' => 'পুনরায় স্ক্যান শুরু হয়েছে, কিছুক্ষণ পর রিফ্রেশ করুন।'], 202);
    }

    /* ------------------------------------------------------------------ */

    /** Spatie Activitylog-er causer = creator (apnar existing /creators API-r moto) */
    private function creatorQuery($user)
    {
        return AiContentReport::query()->whereExists(function ($q) use ($user) {
            $q->select(DB::raw(1))
                ->from('activity_log')
                ->whereColumn('activity_log.subject_type', 'ai_content_reports.reportable_type')
                ->whereColumn('activity_log.subject_id', 'ai_content_reports.reportable_id')
                ->where('activity_log.causer_id', $user->getKey())
                ->where('activity_log.causer_type', $user->getMorphClass());
        });
    }

    private function findCreatorReport(Request $request, string $type, string $id): ?AiContentReport
    {
        $class = null;
        foreach (config('ai_detection.models', []) as $c => $cfg) {
            if (($cfg['key'] ?? null) === $type) {
                $class = $c;
                break;
            }
        }

        if (! $class) {
            return null;
        }

        return $this->creatorQuery($request->user())
            ->where('reportable_type', $class)
            ->where('reportable_id', $id)
            ->first();
    }

    private function presentReport(AiContentReport $r, bool $withLayers): array
    {
        $cfg = config('ai_detection.models.' . $r->modelClass(), []);
        [$risk, $riskLabel] = $this->risk($r->score);

        $row = [
            'type'        => $cfg['key'] ?? $r->shortType(),
            'type_label'  => $cfg['label'] ?? $r->shortType(),
            'id'          => $r->reportable_id,
            'title'       => $r->title,
            'score'       => $r->score,
            'risk'        => $risk,
            'risk_label'  => $riskLabel,
            'verdict'     => $r->verdict,
            'is_pending'  => (bool) $r->actioned_at,
            'is_approved' => (bool) $r->is_whitelisted,
            'word_count'  => $r->word_count,
            'scanned_at'  => $r->scanned_at?->toIso8601String(),
        ];

        if ($r->actioned_at) {
            $row['message'] = 'এই কনটেন্টে AI-লেখার ঝুঁকি বেশি পাওয়ায় অ্যাডমিন রিভিউয়ের জন্য সাময়িকভাবে অপ্রকাশিত রাখা হয়েছে। নিজের ভাষায় সম্পাদনা করুন।';
        }

        if ($withLayers) {
            $row['layers'] = $this->publicLayers($r->layers ?? []);
            $row['tips'] = $this->tips($r->layers ?? []);
            $row['disclaimer'] = self::DISCLAIMER;
        }

        return $row;
    }

    /** internal weight/metrics lukiye shudhu dorkari ongsho */
    private function publicLayers(array $layers): array
    {
        return array_values(array_map(fn($l) => [
            'key'   => $l['key'],
            'label' => $l['label'],
            'score' => $l['score'],
            'notes' => $l['notes'] ?? [],
        ], $layers));
    }

    private function tips(array $layers): array
    {
        $tips = [];
        foreach ($layers as $l) {
            if (($l['score'] ?? null) !== null && $l['score'] >= 50 && isset(self::TIPS[$l['key']])) {
                $tips[] = self::TIPS[$l['key']];
            }
        }

        return $tips;
    }

    /** @return array{0: string, 1: string} */
    private function risk(?int $score): array
    {
        $t = config('ai_detection.thresholds');

        if ($score === null) {
            return ['unknown', 'অজানা'];
        }
        if ($score >= $t['action']) {
            return ['high', 'উচ্চ ঝুঁকি'];
        }
        if ($score >= $t['review']) {
            return ['medium', 'মাঝারি ঝুঁকি'];
        }

        return ['low', 'কম ঝুঁকি'];
    }
}