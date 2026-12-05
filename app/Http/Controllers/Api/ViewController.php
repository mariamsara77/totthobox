<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommunityPost;
use App\Services\VisitorTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Jenssegers\Agent\Agent;

class ViewController extends Controller
{
    /**
     * Supported content types.
     *
     * Existing model registry.
     */
    private const TYPES = [
        'community_post' => [CommunityPost::class, 'slug'],
        'tourism'        => [\App\Models\TourismBd::class, 'slug'],
        'history'        => [\App\Models\HistoryBd::class, 'slug'],
        'establishment'  => [\App\Models\EstablishmentBd::class, 'slug'],
        'person'         => [\App\Models\Person::class, 'slug'],
        'intro'          => [\App\Models\IntroBd::class, 'slug'],
        'holiday'        => [\App\Models\Holiday::class, 'slug'],
        'app'            => [\App\Models\AppResource::class, 'slug'],
        'news'           => [\App\Models\NewsHeading::class, 'slug'],
        'sign'            => [\App\Models\Sign::class, 'slug'],
    ];

    /**
     * Same visitor + same content:
     * One counted view per 30 minutes.
     */
    private const DEDUP_MINUTES = 30;

    public function __construct(
        protected VisitorTrackingService $trackingService
    ) {}

    public function store(Request $request): JsonResponse
    {
        // 1. Validate request
        $data = $request->validate([
            'type' => [
                'required',
                'string',
                Rule::in(array_keys(self::TYPES)),
            ],

            'key' => [
                'required',
                'string',
                'max:191',
            ],
        ]);

        // 2. Bot / crawler filtering
        $agent = new Agent();
        $agent->setUserAgent((string) $request->userAgent());

        if ($agent->isRobot()) {
            return response()->json([
                'counted' => false,
                'reason' => 'bot',
            ]);
        }

        // 3. Resolve existing visitor
        $visitor = $this->trackingService->resolveVisitor($request);

        if (! $visitor) {
            return response()->json([
                'counted' => false,
                'reason' => 'visitor_not_resolved',
            ]);
        }

        // 4. Resolve authenticated user
        $userId = $this->trackingService->resolveUserId($request);

        // 5. Find content model
        [$model, $column] = self::TYPES[$data['type']];

        $item = $model::query()
            ->where($column, $data['key'])
            ->first();

        if (! $item) {
            return response()->json([
                'counted' => false,
                'message' => 'Content not found',
            ], 404);
        }

        // 6. Exclude own content views
        if (
            $userId &&
            isset($item->user_id) &&
            (int) $item->user_id === $userId
        ) {
            return response()->json([
                'counted' => false,
                'reason' => 'own_content',
                'views_count' => (int) $item->views_count,
            ]);
        }

        // 7. Identify visitor
        // Logged-in users: account-based identity
        // Guests: existing Visitor database ID

        $identity = $userId
            ? 'user:' . $userId
            : 'visitor:' . $visitor->id;

        // 8. Unique deduplication key
        $cacheKey = sprintf(
            'content:view:%s:%s:%s',
            $data['type'],
            $item->getKey(),
            sha1($identity)
        );

        // 9. Atomic duplicate prevention
        $counted = Cache::add(
            $cacheKey,
            true,
            now()->addMinutes(self::DEDUP_MINUTES)
        );

        // 10. Increment only for a new view
        if ($counted) {
            try {
                $item->increment('views_count');
            } catch (\Throwable $e) {
                // Allow retry if database increment fails
                Cache::forget($cacheKey);

                throw $e;
            }

            $item->refresh();
        }

        // 11. API response
        return response()->json([
            'counted' => $counted,
            'views_count' => (int) $item->views_count,
            'dedup_minutes' => self::DEDUP_MINUTES,
        ]);
    }
}