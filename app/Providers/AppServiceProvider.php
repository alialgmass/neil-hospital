<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        $this->ensureLogsDatabaseExists();
        $this->configureDefaults();
    }

    /**
     * Laravel refuses to open a SQLite database whose file is missing, so the
     * "logs" connection (activity log, Telescope) creates its file on first boot.
     */
    protected function ensureLogsDatabaseExists(): void
    {
        $path = config('database.connections.logs.database');

        if (config('database.connections.logs.driver') !== 'sqlite' || ! is_string($path) || $path === ':memory:') {
            return;
        }

        if (! file_exists($path) && is_dir(dirname($path))) {
            touch($path);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
