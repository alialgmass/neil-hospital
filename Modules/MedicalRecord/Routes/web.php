<?php

use Illuminate\Support\Facades\Route;
use Modules\MedicalRecord\Controllers\DrugDoseController;
use Modules\MedicalRecord\Controllers\EpisodeController;
use Modules\MedicalRecord\Controllers\FormInstanceController;
use Modules\MedicalRecord\Controllers\MonitoringController;
use Modules\MedicalRecord\Controllers\PaperScanController;
use Modules\MedicalRecord\Controllers\PrintController;
use Modules\MedicalRecord\Controllers\SectionController;

Route::middleware(['auth', 'verified'])->prefix('medical-record')->name('medical-record.')->group(function () {
    Route::post('/bookings/{booking}/episode', [EpisodeController::class, 'store'])
        ->middleware('can:medical_record.index.write')
        ->name('episodes.store');

    Route::get('/monitoring', [MonitoringController::class, 'index'])
        ->middleware('can:medical_record.manage')
        ->name('monitoring');

    Route::middleware('can:medical_record.view')->group(function () {
        Route::post('/episodes/{episode}/discharge', [EpisodeController::class, 'discharge'])->name('episodes.discharge');
        Route::post('/episodes/{episode}/close', [EpisodeController::class, 'close'])->name('episodes.close');
        Route::post('/episodes/{episode}/tracking', [EpisodeController::class, 'track'])
            ->middleware('can:medical_record.tracking.write')
            ->name('episodes.tracking');
        Route::post('/episodes/{episode}/cancel', [EpisodeController::class, 'cancel'])
            ->middleware('can:medical_record.manage')
            ->name('episodes.cancel');

        Route::post('/episodes/{episode}/forms/{formCode}', [FormInstanceController::class, 'store'])
            ->where('formCode', '[A-Za-z0-9.\-]+')
            ->name('forms.store');
        Route::get('/forms/{formInstance}', [FormInstanceController::class, 'show'])->name('forms.show');

        Route::put('/forms/{formInstance}/sections/{sectionKey}', [SectionController::class, 'update'])
            ->where('sectionKey', '[a-z0-9_]+')
            ->name('sections.update');
        Route::post('/forms/{formInstance}/sections/{sectionKey}/sign', [SectionController::class, 'sign'])
            ->where('sectionKey', '[a-z0-9_]+')
            ->name('sections.sign');
        Route::post('/forms/{formInstance}/sections/{sectionKey}/amend', [SectionController::class, 'amend'])
            ->where('sectionKey', '[a-z0-9_]+')
            ->name('sections.amend');
        Route::post('/forms/{formInstance}/sections/{sectionKey}/override', [SectionController::class, 'override'])
            ->where('sectionKey', '[a-z0-9_]+')
            ->name('sections.override');

        Route::middleware('can:medical_record.print')->group(function () {
            Route::get('/episodes/{episode}/print', [PrintController::class, 'episode'])->name('episodes.print');
            Route::get('/forms/{formInstance}/print', [PrintController::class, 'form'])->name('forms.print');
        });

        Route::post('/forms/{formInstance}/scans', [PaperScanController::class, 'store'])->name('scans.store');
        Route::post('/forms/{formInstance}/doses', [DrugDoseController::class, 'store'])->name('doses.store');
        Route::post('/forms/{formInstance}/doses/{dose}/check', [DrugDoseController::class, 'check'])->name('doses.check');
    });
});
