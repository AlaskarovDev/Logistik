<?php

use App\Http\Controllers\Api\Finax\DataController;
use Illuminate\Support\Facades\Route;

// Data endpoints used by Finax (drivers, absences, trips, proof of delivery).
Route::prefix('finax')->middleware('throttle:integration')->group(function () {
    Route::post('cancel', [DataController::class, 'cancel'])->middleware(['api.client:orders:write', 'idempotent']);

    Route::middleware(['api.client:drivers:write', 'idempotent'])->group(function () {
        Route::post('drivers', [DataController::class, 'drivers']);
        Route::post('absences', [DataController::class, 'absences']);
    });

    Route::middleware('api.client:trips:read')->group(function () {
        Route::get('overview', [DataController::class, 'overview']);
        Route::get('trips', [DataController::class, 'trips']);
        Route::get('pod/{pod}/{kind}/{index?}', [DataController::class, 'pod'])
            ->whereNumber(['pod', 'index'])->whereIn('kind', ['signature', 'photo']);
    });
});
