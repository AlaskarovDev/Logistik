<?php

use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\TelemetryController;
use App\Http\Controllers\Mobile\AuthController as MobileAuthController;
use App\Http\Controllers\Mobile\DriverController;
use App\Http\Controllers\Mobile\WarehouseController;
use App\Http\Controllers\Mobile\InspectionController;
use Illuminate\Support\Facades\Route;

/*
| Integration API (ERP, Excel bridges, connectors) — authenticated with API keys.
| Every route requires a scope; writes honour the Idempotency-Key header.
*/
// A GPS server sends one request per point, so it has its own limit.
Route::post('v1/telemetry', [TelemetryController::class, 'store'])->middleware(['throttle:telemetry', 'api.client:telemetry:write']);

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
        Route::post('orders/waybills', [OrderController::class, 'waybills']);
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order');
    });

    Route::middleware('api.client:stock:read')->group(function () {
        Route::get('stock', [StockController::class, 'index']);
        Route::get('receipts/external/{externalId}', [StockController::class, 'showReceipt'])->where('externalId', '.+');
    });
    Route::middleware(['api.client:stock:write', 'idempotent'])->group(function () {
        Route::post('receipts', [StockController::class, 'upsertReceipt']);
    });
});

/*
| Mobile API (driver / warehouse apps) — Sanctum tokens bound to a device.
*/
Route::prefix('mobile/v1')->group(function () {
    Route::post('auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:mobile-login');

    Route::middleware(['auth:sanctum', 'mobile.client', 'throttle:api'])->group(function () {
        Route::get('me', [MobileAuthController::class, 'me']);
        Route::post('me/password', [MobileAuthController::class, 'changePassword'])->middleware('throttle:6,1');
        Route::post('me/push-token', [MobileAuthController::class, 'pushToken']);
        Route::post('auth/logout', [MobileAuthController::class, 'logout']);
    });

    Route::middleware(['auth:sanctum', 'mobile.client:driver', 'throttle:api'])->prefix('driver')->group(function () {
        Route::get('trips', [DriverController::class, 'trips']);
        Route::get('trips/{trip}', [DriverController::class, 'trip'])->whereNumber('trip');
        Route::post('trips/{trip}/start', [DriverController::class, 'start'])->whereNumber('trip');
        Route::post('trips/{trip}/finish', [DriverController::class, 'finish'])->whereNumber('trip');
        Route::post('stops/{stop}/arrive', [DriverController::class, 'arrive'])->whereNumber('stop');
        Route::post('stops/{stop}/complete', [DriverController::class, 'complete'])->whereNumber('stop');
        Route::post('stops/{stop}/skip', [DriverController::class, 'skip'])->whereNumber('stop');
        Route::post('stops/{stop}/unskip', [DriverController::class, 'unskip'])->whereNumber('stop');
        Route::post('trips/{trip}/reoptimize', [DriverController::class, 'reoptimize'])->whereNumber('trip')->middleware('throttle:20,1');
        Route::get('lookup', [DriverController::class, 'lookup']);
        Route::get('documents', [DriverController::class, 'documents']);
        Route::post('gps', [DriverController::class, 'gps']);
        Route::get('inspection-checklist', [InspectionController::class, 'checklist']);
        Route::post('inspections', [InspectionController::class, 'store']);
        Route::post('fuel', [InspectionController::class, 'fuel']);
        Route::get('reasons', [DriverController::class, 'reasons']);
    });

    Route::middleware(['auth:sanctum', 'mobile.client:warehouse', 'throttle:api'])->prefix('warehouse')->group(function () {
        Route::get('warehouses', [WarehouseController::class, 'warehouses']);
        Route::get('scan', [WarehouseController::class, 'scan']);
        Route::get('stock', [WarehouseController::class, 'stock']);
        Route::get('tasks', [WarehouseController::class, 'tasks']);
        Route::post('tasks/{task}/confirm', [WarehouseController::class, 'confirmTask'])->whereNumber('task');
        Route::get('pick-lists', [WarehouseController::class, 'pickLists']);
        Route::get('pick-lists/{pickList}', [WarehouseController::class, 'pickList'])->whereNumber('pickList');
        Route::post('pick-lists/{pickList}/load', [WarehouseController::class, 'load'])->whereNumber('pickList');
        Route::get('receipts', [WarehouseController::class, 'receipts']);
        Route::get('receipts/{receipt}', [WarehouseController::class, 'receipt'])->whereNumber('receipt');
        Route::post('receipts/{receipt}/lines/{line}/receive', [WarehouseController::class, 'receiveLine'])->whereNumber(['receipt', 'line']);
        Route::post('receipts/{receipt}/close', [WarehouseController::class, 'closeReceipt'])->whereNumber('receipt');
        Route::get('counts', [WarehouseController::class, 'counts']);
        Route::get('counts/{countSession}', [WarehouseController::class, 'countSession'])->whereNumber('countSession');
        Route::post('counts/{countSession}/count', [WarehouseController::class, 'count'])->whereNumber('countSession');
    });
});

// Finax: pairing and user sync, then the data endpoints.
require __DIR__.'/finax_connect.php';
require __DIR__.'/finax_data.php';
