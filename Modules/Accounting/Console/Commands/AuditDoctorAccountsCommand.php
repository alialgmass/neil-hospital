<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Modules\Admin\Models\Setting;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorLedgerAuditService;
use Modules\Doctor\Services\DoctorShareLookup;

/**
 * Per doctor: the dues and payouts on the doctor-claims screen against the
 * doctor's payable account in the ledger, and every booking, payout, voucher
 * and duplicate account behind a difference.
 *
 * Read-only unless --apply is given together with --fix-insurance-fee (the
 * ledger tables are MyISAM, so nothing can be rolled back: run without
 * --apply first and check the list).
 */
class AuditDoctorAccountsCommand extends Command
{
    protected $signature = 'accounting:audit-doctors
        {--doctor= : Doctor id, or part of the name}
        {--from= : Period start (YYYY-MM-DD); defaults to the first doctor-dues entry in the ledger}
        {--to= : Period end (YYYY-MM-DD); defaults to today}
        {--fix-insurance-fee= : Default doctor fee for insurance cases whose service has none; lists the cases it would re-post}
        {--apply : With --fix-insurance-fee: save the default and re-post the cases}
        {--alert : Only report doctors with a gap; exit with failure when there is one}';

    protected $description = 'Compare each doctor\'s dues and payouts on the claims screen with their payable account in the ledger';

    public function handle(DoctorLedgerAuditService $audit, SyncDoctorEntitlementAction $syncEntitlement): int
    {
        $from = $this->option('from') ?: $audit->ledgerStartDate();
        $to = $this->option('to') ?: today()->toDateString();
        $doctors = $this->doctors();

        if ($doctors->isEmpty()) {
            $this->error('لا يوجد طبيب بهذا الاسم.');

            return self::FAILURE;
        }

        $this->info("الفترة: {$from} → {$to}");

        $reports = $doctors->map(fn (Doctor $doctor) => $audit->audit($doctor, $from, $to));
        $withGaps = $reports->filter(fn (array $report) => $this->hasGap($report));

        $this->table(
            ['الطبيب', 'الحساب', 'أتعاب الشاشة', 'لم تُرحّل بعد', 'أتعاب الميزان', 'فرق الأتعاب', 'مصروف الشاشة', 'مصروف الميزان', 'فرق المصروف'],
            ($this->option('alert') ? $withGaps : $reports)->map(fn (array $report) => [
                $report['doctor']['name'],
                $report['doctor']['account_code'] ?? '—',
                $report['screen_dues'],
                $report['not_yet_posted'],
                $report['ledger_dues'],
                $report['dues_gap'],
                $report['screen_paid'],
                $report['ledger_paid'],
                $report['paid_gap'],
            ])->all(),
        );

        if (! $this->option('alert')) {
            $withGaps->merge($reports->filter(fn (array $report) => $report['duplicate_payments'] !== [] || $report['insurance_zero_share'] !== []))
                ->unique(fn (array $report) => $report['doctor']['id'])
                ->each(fn (array $report) => $this->printDetails($report));
        }

        if ($this->option('fix-insurance-fee') !== null) {
            $this->fixInsuranceFee($reports->pluck('insurance_zero_share')->flatten(1)->all(), $syncEntitlement);
        }

        if ($withGaps->isNotEmpty()) {
            $message = 'فرق بين شاشة المستحقات والميزان عند '.$withGaps->count().' طبيب: '.$withGaps->pluck('doctor.name')->implode('، ');
            Log::warning("accounting:audit-doctors — {$message}", ['from' => $from, 'to' => $to]);
            $this->warn($message);

            return $this->option('alert') ? self::FAILURE : self::SUCCESS;
        }

        $this->info('لا يوجد فرق: الشاشة والميزان متطابقين لكل الأطباء.');

        return self::SUCCESS;
    }

    /** @return Collection<int, Doctor> */
    private function doctors()
    {
        $search = $this->option('doctor');

        if (! $search) {
            return Doctor::where('is_active', true)->orderBy('name')->get();
        }

        return Doctor::whereKey($search)->get()->whenEmpty(
            fn () => Doctor::where('name', 'like', '%'.$search.'%')->orderBy('name')->get(),
        );
    }

    /** @param  array<string, mixed>  $report */
    private function hasGap(array $report): bool
    {
        return abs($report['dues_gap']) >= 0.01 || abs($report['paid_gap']) >= 0.01;
    }

    /** @param  array<string, mixed>  $report */
    private function printDetails(array $report): void
    {
        $this->newLine();
        $this->line("<options=bold>{$report['doctor']['name']}</> — الحساب {$report['doctor']['account_code']}");

        if ($report['booking_gaps'] !== []) {
            $this->line('حالات أتعابها في الميزان غير الشاشة (bookings:resync-accounting يصلّحها):');
            $this->table(['ملف', 'الشاشة', 'الميزان', 'الفرق'], array_map(fn (array $row) => array_values($row), $report['booking_gaps']));
        }

        if ($report['payouts_outside_payments'] !== []) {
            $this->line('مصروف على حساب الطبيب من غير دفعة أطباء (سند خزنة أو قيد يدوي):');
            $this->table(['القيد', 'التاريخ', 'المبلغ', 'المصدر', 'المرجع', 'البيان'], array_map(fn (array $row) => array_values($row), $report['payouts_outside_payments']));
        }

        if ($report['payments_without_ledger'] !== []) {
            $this->line('دفعات أطباء من غير قيد في الميزان:');
            $this->table(['الدفعة', 'التاريخ', 'المبلغ'], array_map(fn (array $row) => array_values($row), $report['payments_without_ledger']));
        }

        if ($report['duplicate_payments'] !== []) {
            $this->line('دفعات مكررة (نفس المبلغ ونفس اليوم) — راجعها وألغِ المكرر من شاشة مدفوعات الأطباء:');
            $this->table(['الدفعات', 'التاريخ', 'المبلغ'], array_map(fn (array $row) => [implode(' ، ', $row['payment_ids']), $row['paid_at'], $row['amount']], $report['duplicate_payments']));
        }

        if ($report['insurance_zero_share'] !== []) {
            $this->line('حالات تأمين نصيب الطبيب فيها صفر (--fix-insurance-fee):');
            $this->table(['ملف', 'المريض', 'التاريخ'], array_map(fn (array $row) => [$row['file_no'], $row['patient_name'], $row['date']], $report['insurance_zero_share']));
        }

        if ($report['duplicate_accounts'] !== []) {
            $this->line('حسابات تانية في الدليل بنفس الاسم (accounting:merge-doctor-account):');
            $this->table(['الكود', 'الاسم', 'الرصيد'], array_map(fn (array $row) => [$row['code'], $row['name'], $row['balance']], $report['duplicate_accounts']));
        }

        if ($report['opening_balance'] != 0.0) {
            $this->line("رصيد افتتاحي (خارج المقارنة): {$report['opening_balance']}");
        }
    }

    /** @param  list<array{booking_id: string, file_no: string, patient_name: string|null, date: string}>  $cases */
    private function fixInsuranceFee(array $cases, SyncDoctorEntitlementAction $syncEntitlement): void
    {
        $fee = (float) $this->option('fix-insurance-fee');

        if ($fee <= 0) {
            $this->error('--fix-insurance-fee لازم يكون رقم أكبر من صفر.');

            return;
        }

        $this->newLine();
        $this->line('حالات التأمين اللي هتاخد الأتعاب الافتراضية ('.$fee.'): '.count($cases));

        if (! $this->option('apply')) {
            $this->comment('معاينة فقط — أضف --apply للحفظ.');

            return;
        }

        Setting::setValue(DoctorShareLookup::INSURANCE_DEFAULT_FEE_SETTING, (string) $fee, 'accounting');

        foreach ($cases as $case) {
            $booking = Booking::find($case['booking_id']);

            if ($booking !== null) {
                $syncEntitlement->execute($booking);
            }
        }

        $this->info('تم حفظ الأتعاب الافتراضية وإعادة ترحيل '.count($cases).' حالة.');
    }
}
