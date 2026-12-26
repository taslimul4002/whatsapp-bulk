<?php

use App\Http\Controllers\BroadcastApiController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active', 'throttle:60,1'])->prefix('v1')->group(function (): void {
    Route::get('/broadcasts', [BroadcastApiController::class, 'index']);
    Route::get('/broadcasts/{broadcast}', [BroadcastApiController::class, 'show'])->whereNumber('broadcast');
});
