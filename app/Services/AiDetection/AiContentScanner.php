<?php

namespace App\Services\AiDetection;

use App\Models\AiContentReport;
use Illuminate\Database\Eloquent\Model;

class AiContentScanner
{
    public function __construct(private AiContentDetector $detector) {}

    public function scan(Model $model, bool $force = false, ?bool $allowAction = null): ?AiContentReport
    {
        $cfg = config('ai_detection.models.' . $model::class);
        if (! $cfg) {
            return null;
        }

        $raw  = $this->collectText($model, $cfg['fields']);
        $hash = hash('sha256', $raw);

        $report = AiContentReport::firstOrNew([
            'reportable_type' => $model->getMorphClass(),
            'reportable_id'   => (string) $model->getKey(),
        ]);

        if (! $force && $report->exists && $report->content_hash === $hash && $report->scanned_at) {
            return $report; // content bodlayni, abar scan dorkar nai
        }

        $result = $this->detector->analyze($raw);

        if ($report->content_hash !== $hash) {
            $report->is_whitelisted = false; // content bodlale approval reset
        }

        $report->fill([
            'title'        => mb_substr((string) $model->getAttribute($cfg['title'] ?? 'id'), 0, 250),
            'score'        => $result['score'],
            'verdict'      => $result['verdict'],
            'language'     => $result['language'],
            'word_count'   => $result['word_count'],
            'content_hash' => $hash,
            'layers'       => $result['layers'],
            'scan_count'   => ($report->scan_count ?? 0) + 1,
            'scanned_at'   => now(),
        ])->save();

        $allowAction ??= (bool) config('ai_detection.auto_action');

        if ($allowAction && $result['verdict'] === 'ai' && ! $report->is_whitelisted) {
            $this->flag($report, $model, $cfg);
        }

        return $report;
    }

    /** on_flag column gulo set kore (status=0 / is_published=false / 'pending') */
    public function flag(AiContentReport $report, ?Model $model = null, ?array $cfg = null, bool $ignoreWhen = false): bool
    {
        $model ??= $report->reportable;
        if (! $model || $report->actioned_at) {
            return false;
        }

        $cfg ??= config('ai_detection.models.' . $model::class);
        if (! $cfg || empty($cfg['on_flag'])) {
            return false; // report-only model
        }

        if (! $ignoreWhen) {
            foreach ($cfg['act_when'] ?? [] as $col => $vals) {
                if (! in_array($model->getAttribute($col), (array) $vals)) {
                    return false;
                }
            }
        }

        $prev = [];
        foreach (array_keys($cfg['on_flag']) as $col) {
            $prev[$col] = $model->getRawOriginal($col);
        }

        $this->applyState($model, $cfg['on_flag']);
        $report->forceFill(['previous_state' => $prev, 'actioned_at' => now()])->save();

        return true;
    }

    public function restore(AiContentReport $report): bool
    {
        if (! $report->actioned_at) {
            return false;
        }

        $model = $report->reportable;
        if ($model && $report->previous_state) {
            $this->applyState($model, $report->previous_state);
        }

        $report->forceFill(['actioned_at' => null, 'previous_state' => null])->save();

        return true;
    }

    /** Admin bole "eta human-written": restore + whitelist */
    public function approve(AiContentReport $report, int|string|null $userId = null): void
    {
        $this->restore($report);
        $report->forceFill([
            'is_whitelisted' => true,
            'approved_at'    => now(),
            'approved_by'    => is_numeric($userId) ? (int) $userId : null,
        ])->save();
    }

    /**
     * save() use kori (quietly noy) jate apnar model-er cache()->flush(), Scout index ar
     * response-cache ager moto update hoy. Activity log bondho rakhi jate admin/system
     * "creator" hishebe /creators API-te na dhoke.
     */
    private function applyState(Model $model, array $attrs): void
    {
        $canToggle = method_exists($model, 'disableLogging') && method_exists($model, 'enableLogging');

        if ($canToggle) {
            $model->disableLogging();
        }

        try {
            $model->forceFill($attrs)->save();
        } finally {
            if ($canToggle) {
                $model->enableLogging();
            }
        }
    }

    private function collectText(Model $model, array $fields): string
    {
        $parts = [];
        foreach ($fields as $f) {
            $v = $model->getAttribute($f);
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            if (is_string($v) && trim($v) !== '') {
                $parts[] = $v;
            }
        }

        return implode("\n\n", $parts);
    }
}