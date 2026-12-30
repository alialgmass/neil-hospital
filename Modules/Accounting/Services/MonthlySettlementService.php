<?php

namespace Modules\Accounting\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\AccountGroup;
use Modules\Accounting\Models\MonthlySettlement;
use Modules\Doctor\Models\DoctorPayment;

class MonthlySettlementService
{
    /**
     * Preview the settlement data for a specific month.
     */
    public function preview(string $monthPeriod): array
    {
        $startOfMonth = Carbon::parse($monthPeriod.'-01')->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        $movement = fn (AccountGroup $group, string $column): float => (float) DB::table('journal_entries')
            ->join('accounts', "journal_entries.{$column}", '=', 'accounts.id')
            ->where('accounts.group', $group->value)
            ->whereDate('journal_entries.date', '>=', $startOfMonth->toDateString())
            ->whereDate('journal_entries.date', '<=', $endOfMonth->toDateString())
            ->sum('journal_entries.amount');

        // 1. Revenue net of what was reversed, discounted or refunded (credits − debits)
        $revenue = round($movement(AccountGroup::Revenues, 'credit_account_id') - $movement(AccountGroup::Revenues, 'debit_account_id'), 2);

        // 2. Expenses net of what was reversed (debits − credits)
        $expenses = round($movement(AccountGroup::Expenses, 'debit_account_id') - $movement(AccountGroup::Expenses, 'credit_account_id'), 2);

        // 3. Calculate Doctor Claims (Payments recorded in this period)
        $drClaims = DoctorPayment::whereBetween('paid_at', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
            ->sum('amount');

        $net = round($revenue - $expenses, 2);

        return [
            'month' => $monthPeriod,
            'total_revenue' => $revenue,
            'total_expenses' => $expenses,
            'total_doctor_claims' => (float) $drClaims,
            'net_surplus_deficit' => $net,
            'is_locked' => $this->isLocked($monthPeriod),
        ];
    }

    /**
     * Lock the period and save the settlement record.
     */
    public function lock(string $monthPeriod, ?string $notes = null): MonthlySettlement
    {
        $data = $this->preview($monthPeriod);

        return MonthlySettlement::updateOrCreate(
            ['month_period' => $monthPeriod],
            [
                'total_revenue' => $data['total_revenue'],
                'total_expenses' => $data['total_expenses'],
                'total_doctor_claims' => $data['total_doctor_claims'],
                'net_surplus_deficit' => $data['net_surplus_deficit'],
                'is_locked' => true,
                'locked_at' => now(),
                'locked_by' => auth()->id(),
                'notes' => $notes,
            ]
        );
    }

    /**
     * Check if a month is locked.
     */
    public function isLocked(string $monthPeriod): bool
    {
        return MonthlySettlement::where('month_period', $monthPeriod)
            ->where('is_locked', true)
            ->exists();
    }

    /**
     * Check if a specific date falls within a locked period.
     */
    public function isDateLocked(string $date): bool
    {
        $period = Carbon::parse($date)->format('Y-m');

        return $this->isLocked($period);
    }

    /**
     * The date an automatic entry belonging to $date is posted on: the date
     * itself, or — when its month is closed — today, or the start of the
     * first open month after today.
     */
    public function openPostingDate(string $date): string
    {
        if (! $this->isDateLocked($date)) {
            return $date;
        }

        $openDate = today();

        while ($this->isLocked($openDate->format('Y-m'))) {
            $openDate = $openDate->startOfMonth()->addMonthNoOverflow();
        }

        return $openDate->toDateString();
    }

    /**
     * Whether an entry sits on another day than the one it belongs to. An
     * entry of a closed month is where openPostingDate() put it, or was
     * there before the month closed: either way it stays.
     */
    public function isMisdated(string $entryDate, string $expectedDate): bool
    {
        return $entryDate !== $expectedDate && ! $this->isDateLocked($expectedDate);
    }

    /**
     * Refuse a date the user typed themselves inside a closed month.
     *
     * @throws ValidationException
     */
    public function assertDateOpen(string $date, string $field = 'date'): void
    {
        if ($this->isDateLocked($date)) {
            throw ValidationException::withMessages([
                $field => 'شهر '.Carbon::parse($date)->format('Y-m').' مقفل — سجّل الحركة بتاريخ شهر مفتوح.',
            ]);
        }
    }
}
