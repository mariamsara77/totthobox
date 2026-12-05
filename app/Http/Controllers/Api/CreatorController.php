<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserCreatorResource;
use App\Services\CreatorService;

class CreatorController extends Controller
{
    public function __construct(private CreatorService $creators) {}

    // GET /api/creators/{type}
    public function index(string $type)
    {
        return UserCreatorResource::collection(
            $this->creators->forType($this->resolveModel($type))
        );
    }

    // GET /api/creators/{type}/{id}
    public function show(string $type, int $id)
    {
        return UserCreatorResource::collection(
            $this->creators->forItem($this->resolveModel($type), $id)
        );
    }

    private function resolveModel(string $type): string
    {
        $model = config("creators.types.{$type}");
        abort_unless($model, 404, 'Unknown creator type');

        return $model;
    }
}