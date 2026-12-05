<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VisitorEvent;
use App\Services\VisitorTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ActivitySyncController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 8192;

    public function __construct(
        protected VisitorTrackingService $trackingService
    ) {}

    /**
     * Sync offline/buffered activity events from the client.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'activities'             => ['required', 'array', 'max:100'],
            'activities.*.type'      => ['required', 'string', 'max:50'],
            'activities.*.key'       => ['required', 'string', 'max:100'],
            'activities.*.value'     => ['nullable'],
            'activities.*.timestamp' => ['required', 'numeric'],
            'activities.*.id'        => ['nullable', 'string', 'max:64'],
            'visitor_id'             => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $visitor = $this->trackingService->resolveVisitor($request);

            // Visitor না পেলে (bot / invalid) orphan event বানাব না
            if (! $visitor) {
                return response()->json([
                    'status'  => 'ignored',
                    'message' => 'No visitor resolved',
                    'count'   => 0,
                ]);
            }

            $session = $this->trackingService->resolveActiveSession($visitor);
            $nowTs   = now()->timestamp;
            $minTs   = now()->subDays(30)->timestamp;

            // ১. Validate + normalize
            $rows = [];

            foreach ($validated['activities'] as $item) {
                $ts = $this->normalizeTimestamp((int) $item['timestamp']);

                // future (+60s) বা ৩০ দিনের বেশি পুরোনো হলে বাদ
                if ($ts > $nowTs + 60 || $ts < $minTs) {
                    continue;
                }

                $eventUuid = isset($item['id']) && Str::isUuid($item['id'])
                    ? (string) $item['id']
                    : (string) Str::uuid();

                $rows[$eventUuid] = [
                    'uuid'  => $eventUuid,
                    'ts'    => $ts,
                    'type'  => Str::limit((string) $item['type'], 50, ''),
                    'key'   => Str::limit((string) $item['key'], 50, ''),
                    'label' => $this->normalizeLabel($item['value'] ?? null),
                    'item'  => $this->buildPayload($item),
                ];
            }

            if (empty($rows)) {
                return response()->json([
                    'status'  => 'success',
                    'message' => 'Synced successfully',
                    'count'   => 0,
                ]);
            }

            // ২. একটি query তে আগে থেকে থাকা uuid গুলো বাদ দাও (N+1 নয়)
            $existing = VisitorEvent::whereIn('event_uuid', array_keys($rows))
                ->pluck('event_uuid')
                ->all();

            $rows = array_diff_key($rows, array_flip($existing));

            // ৩. Bulk insert
            $insert = [];

            foreach ($rows as $row) {
                // Event এর সময়ে session চালু ছিল কিনা দেখে তবেই attach
                $sessionId = $session && $row['ts'] >= $session->started_at->timestamp
                    ? $session->id
                    : null;

                $insert[] = [
                    'visitor_id'     => $visitor->id,
                    'session_id'     => $sessionId,
                    'event_uuid'     => $row['uuid'],
                    'event_category' => $row['type'],
                    'event_action'   => $row['key'],
                    'event_label'    => $row['label'],
                    'payload'        => json_encode($row['item'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at'     => now()->setTimestamp($row['ts'])->toDateTimeString(),
                ];
            }

            $count = $insert ? VisitorEvent::insertOrIgnore($insert) : 0;

            if ($count > 0) {
                $this->trackingService->touchVisitor($visitor);
            }

            return response()->json([
                'status'  => 'success',
                'message' => 'Synced successfully',
                'count'   => $count,
            ]);
        } catch (\Throwable $e) {
            Log::error('Offline sync failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Sync failed',
            ], 500);
        }
    }

    /* -----------------------------------------------------------------
     |  PRIVATE HELPERS
     | ----------------------------------------------------------------- */

    /**
     * JavaScript Date.now() = milliseconds, Unix = seconds — দুটোই support করে।
     */
    private function normalizeTimestamp(int $ts): int
    {
        return $ts > 1_000_000_000_000 ? (int) ($ts / 1000) : $ts;
    }

    /**
     * event_label কলাম (100 char) এ আঁটানোর জন্য।
     */
    private function normalizeLabel(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        if (! is_scalar($value) || $value === '') {
            return null;
        }

        return Str::limit((string) $value, 100, '');
    }

    /**
     * Payload ৮KB এর বেশি হলে value বাদ দিয়ে flag বসায়।
     */
    private function buildPayload(array $item): array
    {
        $payload = [
            'id'        => $item['id'] ?? null,
            'type'      => $item['type'],
            'key'       => $item['key'],
            'value'     => $item['value'] ?? null,
            'timestamp' => $item['timestamp'],
        ];

        $size = strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

        if ($size > self::MAX_PAYLOAD_BYTES) {
            $payload['value']     = null;
            $payload['truncated'] = true;
        }

        return $payload;
    }
}