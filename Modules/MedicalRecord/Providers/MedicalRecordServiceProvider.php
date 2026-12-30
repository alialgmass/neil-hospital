<?php

namespace Modules\MedicalRecord\Providers;

use Illuminate\Support\ServiceProvider;

class MedicalRecordServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
    }
}
