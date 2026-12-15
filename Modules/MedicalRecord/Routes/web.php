<?php

use Illuminate\Support\Facades\Route;
use Modules\MedicalRecord\Controllers\DrugDoseController;
use Modules\MedicalRecord\Controllers\EpisodeController;
use Modules\MedicalRecord\Controllers\FormInstanceController;
use Modules\MedicalRecord\Controllers\SectionController;

Route::middleware(['auth', 'verified'])->prefix('medical-record')->name('medical-record.')->group(function () {
    Route::post('/bookings/{booking}/episode', [EpisodeController::class, 'store'])
        ->middleware('can:medical_record.index.write')
        ->name('episodes.store');

    Route::middleware('can:medical_record.view')->group(function () {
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

        Route::post('/forms/{formInstance}/doses', [DrugDoseController::class, 'store'])->name('doses.store');
        Route::post('/forms/{formInstance}/doses/{dose}/check', [DrugDoseController::class, 'check'])->name('doses.check');
    });
});
