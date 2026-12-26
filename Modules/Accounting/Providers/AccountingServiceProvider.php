<?php

namespace Modules\Accounting\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Accounting\Console\Commands\AuditDoctorAccountsCommand;
use Modules\Accounting\Console\Commands\FixInsuranceReceivablesCommand;
use Modules\Accounting\Console\Commands\MergeDoctorAccountCommand;
use Modules\Accounting\Console\Commands\PostMissingItemSalesCommand;
use Modules\Accounting\Console\Commands\PostMonthlyDepreciationCommand;
use Modules\Accounting\Console\Commands\PostOpeningBalancesCommand;
use Modules\Accounting\Console\Commands\ResyncBookingAccountingCommand;
use Modules\Accounting\Console\Commands\VerifyGuideConformanceCommand;
use Modules\Accounting\Repositories\Contracts\JournalRepositoryInterface;
use Modules\Accounting\Repositories\Contracts\TreasuryRepositoryInterface;
use Modules\Accounting\Repositories\JournalRepository;
use Modules\Accounting\Repositories\TreasuryRepository;

class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TreasuryRepositoryInterface::class, TreasuryRepository::class);
        $this->app->bind(JournalRepositoryInterface::class, JournalRepository::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                AuditDoctorAccountsCommand::class,
                FixInsuranceReceivablesCommand::class,
                MergeDoctorAccountCommand::class,
                PostMissingItemSalesCommand::class,
                PostMonthlyDepreciationCommand::class,
                PostOpeningBalancesCommand::class,
                ResyncBookingAccountingCommand::class,
                VerifyGuideConformanceCommand::class,
            ]);
        }

        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            $schedule->command(PostMonthlyDepreciationCommand::class)->monthlyOn(1, '01:00');
            $schedule->command(VerifyGuideConformanceCommand::class)->dailyAt('02:00')->withoutOverlapping();
            $schedule->command(AuditDoctorAccountsCommand::class, ['--alert'])->dailyAt('02:30')->withoutOverlapping();
        });
    }
}
