<?php

use App\Http\Controllers\Finax\ConnectController;
use Illuminate\Support\Facades\Route;

// Pairing, status and user sync with Finax.
Route::prefix('finax')->group(function () {
    Route::post('pair', [ConnectController::class, 'pair'])->middleware('throttle:finax-pair');

    Route::middleware('throttle:integration')->group(function () {
        Route::get('status', [ConnectController::class, 'status'])->middleware('api.client');
        Route::delete('link', [ConnectController::class, 'unlink'])->middleware('api.client');
        Route::post('users', [ConnectController::class, 'users'])->middleware(['api.client:users:sync', 'idempotent']);
    });
});
