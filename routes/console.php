<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Admin\Models\ActivityLog;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Log cleanup (both live on the "logs" connection).
Schedule::command('model:prune', ['--model' => [ActivityLog::class]])
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('telescope:prune', ['--hours' => config('telescope.prune_hours')])
    ->dailyAt('03:15')
    ->withoutOverlapping();
