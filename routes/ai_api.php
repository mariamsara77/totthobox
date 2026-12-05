<?php

use App\Http\Controllers\Api\AiCheckController;
use Illuminate\Support\Facades\Route;

// routes/api.php-er shesh-e ei line jog korun:  require __DIR__ . '/ai_api.php';

Route::prefix('v1')->group(function () {
    // Public: login chhara text paste kore check
    Route::get('/ai-check/info', [AiCheckController::class, 'info']);
    Route::post('/ai-check', [AiCheckController::class, 'check'])->middleware('throttle:10,1');

    // Creator: nijer content-er AI jhuki
    Route::middleware('auth:sanctum')->prefix('creator/ai-risk')->group(function () {
        Route::get('/', [AiCheckController::class, 'myRisk']);
        Route::get('/{type}/{id}', [AiCheckController::class, 'show'])->where('id', '[A-Za-z0-9\-]+');
        Route::post('/{type}/{id}/rescan', [AiCheckController::class, 'rescan'])
            ->where('id', '[A-Za-z0-9\-]+')
            ->middleware('throttle:6,1');
    });
});