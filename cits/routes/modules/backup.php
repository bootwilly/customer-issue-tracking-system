<?php

use App\Http\Controllers\Admin\BackupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'active', 'admin'])->prefix('admin/backups')->name('admin.backups.')->group(function () {
    Route::get('/', [BackupController::class, 'index'])->name('index');
    Route::post('/destinations', [BackupController::class, 'destination'])->name('destination');
    Route::put('/destinations/{destination}', [BackupController::class, 'update'])->whereUuid('destination')->name('update');
    Route::post('/destinations/{destination}/probe', [BackupController::class, 'probe'])->whereUuid('destination')->name('probe');
    Route::put('/destinations/{destination}/credentials', [BackupController::class, 'credentials'])->whereUuid('destination')->name('credentials');
    Route::post('/full', [BackupController::class, 'start'])->name('start');
    Route::post('/cleanup/preview', [BackupController::class, 'cleanupPreview'])->name('cleanup.preview');
    Route::post('/cleanup/{batch}/approve', [BackupController::class, 'cleanupApprove'])->whereUuid('batch')->name('cleanup.approve');
    Route::put('/{run}/retention', [BackupController::class, 'extend'])->whereUuid('run')->name('extend');
    Route::post('/schedules', [BackupController::class, 'schedule'])->name('schedules.create');
    Route::put('/schedules/{schedule}', [BackupController::class, 'schedule'])->whereUuid('schedule')->name('schedules.update');
    Route::put('/schedules/{schedule}/enabled', [BackupController::class, 'toggleSchedule'])->whereUuid('schedule')->name('schedules.toggle');
    Route::post('/{run}/retry', [BackupController::class, 'retry'])->whereUuid('run')->name('retry');
    Route::get('/{run}/{destination}/download', [BackupController::class, 'download'])->whereUuid(['run', 'destination'])->name('download');
    Route::get('/{run}/{destination}/receipt', [BackupController::class, 'receipt'])->whereUuid(['run', 'destination'])->name('receipt');
    Route::get('/{run}/{destination}/restore-set', [BackupController::class, 'restoreSet'])->whereUuid(['run', 'destination'])->name('restore-set');
});
