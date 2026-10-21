<?php

use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\OrderController;
use Illuminate\Support\Facades\Route;

/*
| Integration API (ERP, Excel bridges, connectors) — authenticated with API keys.
| Every route requires a scope; writes honour the Idempotency-Key header.
*/
Route::prefix('v1')->middleware(['throttle:integration'])->group(function () {
    Route::get('ping', fn () => response()->json(['ok' => true, 'time' => now()->toIso8601String()]))
        ->middleware('api.client');

    Route::middleware('api.client:master:read')->group(function () {
        Route::get('customers', [CatalogController::class, 'customers']);
        Route::get('items', [CatalogController::class, 'items']);
        Route::get('warehouses', [CatalogController::class, 'warehouses']);
        Route::get('reasons', [CatalogController::class, 'reasons']);
    });

    Route::middleware(['api.client:master:write', 'idempotent'])->group(function () {
        Route::post('customers', [CatalogController::class, 'upsertCustomer']);
        Route::post('customers/batch', [CatalogController::class, 'batchCustomers']);
        Route::post('items', [CatalogController::class, 'upsertItem']);
        Route::post('items/batch', [CatalogController::class, 'batchItems']);
        Route::post('warehouses', [CatalogController::class, 'upsertWarehouse']);
    });

    Route::middleware('api.client:orders:read')->group(function () {
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/external/{externalId}', [OrderController::class, 'showExternal'])->where('externalId', '.+');
        Route::get('orders/{order}', [OrderController::class, 'show'])->whereNumber('order');
        Route::get('orders/{order}/events', [OrderController::class, 'events'])->whereNumber('order');
    });

    Route::middleware(['api.client:orders:write', 'idempotent'])->group(function () {
        Route::post('orders', [OrderController::class, 'upsert']);
        Route::post('orders/batch', [OrderController::class, 'batchUpsert']);
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order');
    });
});
