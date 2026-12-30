<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AssistantConversationController;
use App\Http\Controllers\DemoRequestController;
use App\Http\Controllers\HmsLandingController;
use App\Http\Controllers\LandingController;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Modules\Reporting\Controllers\DashboardController;

Route::get('/', LandingController::class)->name('home');

Route::prefix('hms')->name('hms.')->group(function () {
    Route::get('{locale?}', HmsLandingController::class)->whereIn('locale', ['ar', 'en'])->name('show');
    Route::post('demo-requests', [DemoRequestController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('demo-requests.store');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class.'@index')->name('dashboard');

    Route::get('demo-requests', [DemoRequestController::class, 'index'])
        ->middleware('can:settings.manage')
        ->name('demo-requests.index');

    Route::middleware('can:assistant.use')->prefix('assistant')->name('assistant.')->group(function () {
        Route::post('chat', AssistantController::class)
            ->middleware('throttle:30,1')
            ->name('chat');
        Route::get('conversations', [AssistantConversationController::class, 'index'])
            ->name('conversations.index');
        Route::get('conversations/{conversation}', [AssistantConversationController::class, 'show'])
            ->whereUuid('conversation')
            ->name('conversations.show');
        Route::delete('conversations/{conversation}', [AssistantConversationController::class, 'destroy'])
            ->whereUuid('conversation')
            ->name('conversations.destroy');
    });
});

require __DIR__.'/settings.php';

$directories = File::directories(base_path('Modules'));
foreach ($directories as $directory) {
    if (file_exists($directory.'/Routes/web.php')) {
        require $directory.'/Routes/web.php';
    }
}
