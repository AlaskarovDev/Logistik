<?php

use App\Http\Controllers\ImportTemplateController;
use App\Http\Controllers\TripPrintController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('imports/template/{type}', ImportTemplateController::class)->name('imports.template');
    Route::get('trips/{trip}/print', TripPrintController::class)->name('trips.print');
});
