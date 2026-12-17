<?php

namespace Modules\Doctor\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Doctor\Repositories\Contracts\DoctorRepositoryInterface;
use Modules\Doctor\Repositories\DoctorRepository;
use Modules\Doctor\Services\DoctorShareLookup;

class DoctorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DoctorRepositoryInterface::class, DoctorRepository::class);

        // One instance per request so DoctorClaimsService and the share
        // strategies see the same batch() preload.
        $this->app->scoped(DoctorShareLookup::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
    }
}
