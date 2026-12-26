<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Doctor\Models\Doctor;

/**
 * Folds a duplicate doctor sub-ledger account into the doctor's own one: its
 * balance moves across in a single transfer entry, any doctor still linked to
 * it is re-linked, and it is deactivated so nothing posts to it again.
 * History stays on the old account; nothing is rewritten.
 *
 * Without --apply it only shows what it would do.
 */
class MergeDoctorAccountCommand extends Command
{
    protected $signature = 'accounting:merge-doctor-account
        {from : Code of the duplicate account, e.g. 2211}
        {into : Code of the doctor\'s own account, e.g. 2239}
        {--apply : Post the transfer and deactivate the duplicate}';

    protected $description = 'Merge a duplicate doctor payable account into the doctor\'s own account';

    public function handle(JournalService $journalService): int
    {
        $masterId = Account::where('code', Subledger::Doctor->masterCode()->value)->value('id');
        $from = Account::where('code', (string) $this->argument('from'))->where('parent_id', $masterId)->first();
        $into = Account::where('code', (string) $this->argument('into'))->where('parent_id', $masterId)->first();

        if ($from === null || $into === null || $from->id === $into->id) {
            $this->error('الحسابين لازم يكونوا حسابين مختلفين تحت دائنو الأطباء.');

            return self::FAILURE;
        }

        $balance = round(
            (float) JournalEntry::where('credit_account_id', $from->id)->sum('amount')
            - (float) JournalEntry::where('debit_account_id', $from->id)->sum('amount'),
            2,
        );
        $linkedDoctors = Doctor::where('payable_account_id', $from->id)->pluck('name');

        $this->line("من {$from->code} {$from->name} إلى {$into->code} {$into->name}");
        $this->line('الرصيد اللي هيتنقل: '.$balance.($balance >= 0 ? ' دائن' : ' مدين'));

        if ($linkedDoctors->isNotEmpty()) {
            $this->line('أطباء مربوطين بالحساب القديم وهيتربطوا بالجديد: '.$linkedDoctors->implode('، '));
        }

        if (! $this->option('apply')) {
            $this->comment('معاينة فقط — أضف --apply للتنفيذ.');

            return self::SUCCESS;
        }

        if (abs($balance) >= 0.01) {
            $journalService->record([
                'date' => today()->toDateString(),
                'description' => "دمج حساب {$from->code} {$from->name} في {$into->code}",
                'debit_account_id' => $balance > 0 ? $from->id : $into->id,
                'credit_account_id' => $balance > 0 ? $into->id : $from->id,
                'amount' => abs($balance),
                'reference' => "MERGE-{$from->code}",
                'source' => JournalSource::SETTLEMENT,
                'idempotency_key' => "merge_doctor_account:{$from->id}:{$into->id}",
            ]);
        }

        Doctor::where('payable_account_id', $from->id)->update(['payable_account_id' => $into->id]);
        $from->update(['is_active' => false]);

        $this->info("تم الدمج، والحساب {$from->code} اتوقف.");

        return self::SUCCESS;
    }
}
