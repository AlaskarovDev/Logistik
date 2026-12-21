<?php

use App\Http\Controllers\FleetFileController;
use App\Http\Controllers\GeoController;
use App\Http\Controllers\ImportTemplateController;
use App\Http\Controllers\PodFileController;
use App\Http\Controllers\PublicTrackingController;
use App\Http\Controllers\TripPrintController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

// Public delivery tracking for end customers (no login).
Route::get('t/{token}', PublicTrackingController::class)->middleware('throttle:30,1')->name('track');

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('imports/template/{type}', ImportTemplateController::class)->name('imports.template');
    Route::get('geo/city/{osmId}/units', [GeoController::class, 'cityUnits'])->whereNumber('osmId')->middleware('throttle:60,1')->name('geo.city-units');
    Route::get('trips/print', [TripPrintController::class, 'batch'])->name('trips.print-batch');
    Route::get('trips/{trip}/print', TripPrintController::class)->name('trips.print');
    Route::get('fleet/documents/{document}/file', [FleetFileController::class, 'document'])->name('fleet.document');
    Route::get('fleet/inspections/{inspection}/photo/{index}', [FleetFileController::class, 'inspectionPhoto'])->whereNumber('index')->name('fleet.inspection-photo');
    Route::get('fleet/vehicle-models/{vehicleModel}/photo', [FleetFileController::class, 'vehicleModelPhoto'])->name('fleet.vehicle-model-photo');
    Route::get('pod/{pod}/{kind}/{index?}', PodFileController::class)->whereIn('kind', ['signature', 'photo'])->whereNumber('index')->name('pod.file');
});
