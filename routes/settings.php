<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;
use Modules\Admin\Controllers\AiProviderController;
use Modules\Admin\Controllers\McpTokenController;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    Route::middleware('can:assistant.use')
        ->prefix('settings/mcp')
        ->name('mcp.')
        ->group(function () {
            Route::get('/', [McpTokenController::class, 'index'])->name('index');
            Route::post('/tokens', [McpTokenController::class, 'store'])->name('store');
            Route::delete('/tokens/{token}', [McpTokenController::class, 'destroy'])
                ->whereNumber('token')
                ->name('destroy');
        });

    Route::middleware('can:settings.manage')
        ->prefix('settings/ai')
        ->name('ai.')
        ->group(function () {
            Route::get('/', [AiProviderController::class, 'index'])->name('index');
            Route::post('/providers', [AiProviderController::class, 'store'])->name('store');
            Route::put('/providers/{aiProvider}', [AiProviderController::class, 'update'])->name('update');
            Route::delete('/providers/{aiProvider}', [AiProviderController::class, 'destroy'])->name('destroy');
            Route::post('/providers/{aiProvider}/activate', [AiProviderController::class, 'activate'])->name('activate');
        });
});
