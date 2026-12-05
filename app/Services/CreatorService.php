<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;

class CreatorService
{
    public function forType(string $modelClass): Collection
    {
        $ids = Cache::remember(
            $this->key($modelClass),
            config('creators.cache_ttl'),
            fn() => $this->causerIds($modelClass)
        );

        return $this->users($ids, config('creators.list_limit'));
    }

    public function forItem(string $modelClass, int $id): Collection
    {
        $ids = Cache::remember(
            $this->key($modelClass, $id),
            config('creators.cache_ttl'),
            fn() => $this->causerIds($modelClass, $id)
        );

        return $this->users($ids);
    }

    public function forget(string $modelClass, ?int $id = null): void
    {
        Cache::forget($this->key($modelClass));
        if ($id) {
            Cache::forget($this->key($modelClass, $id));
        }
    }

    private function causerIds(string $modelClass, ?int $id = null): array
    {
        $subjectType = (new $modelClass)->getMorphClass();
        $causerType  = (new User)->getMorphClass();

        return Activity::query()
            ->where('subject_type', $subjectType)
            ->when($id, fn($q) => $q->where('subject_id', $id))
            ->where('causer_type', $causerType)
            ->whereNotNull('causer_id')
            ->distinct()
            ->pluck('causer_id')
            ->all();
    }

    private function users(array $ids, ?int $limit = null): Collection
    {
        if (empty($ids)) {
            return new Collection();
        }

        return User::query()
            ->whereIn('id', $ids)
            ->select(['id', 'name', 'avatar', 'slug', 'email_verified_at', 'last_active_at', 'profession'])
            ->with('media')
            ->orderByDesc('last_active_at')
            ->when($limit, fn($q) => $q->limit($limit))
            ->get();
    }

    private function key(string $modelClass, ?int $id = null): string
    {
        $base = 'creators:' . class_basename($modelClass);

        return $id ? "{$base}:{$id}" : "{$base}:all";
    }
}