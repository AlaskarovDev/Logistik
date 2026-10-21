<?php

use App\Http\Controllers\ImportTemplateController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('imports/template/{type}', ImportTemplateController::class)->name('imports.template');
});
