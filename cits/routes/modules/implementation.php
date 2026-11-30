<?php

use App\Http\Controllers\ImplementationPlanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'project'])->prefix('plans')->name('plans.')->controller(ImplementationPlanController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/export', 'export')->name('export');
    Route::post('/', 'store')->name('store');
    Route::post('/{plan}/{operation}', 'change')->whereNumber('plan')->name('change');
});
