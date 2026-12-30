<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\AccountGroup;
use Modules\Accounting\Models\Account;

class IncomeStatementService
{
    private const TAX_RATE = 0.15;

    /**
     * Build a detailed income statement grouped by the four sections from the guide:
     * (1) Revenues, (2) Cost of Services, (3) Doctor Fees, (4) Operating Expenses.
     */
    public function get(?string $from = null, ?string $to = null): array
    {
        $debitTotals = $this->sumsBySide('debit_account_id', $from, $to);
        $creditTotals = $this->sumsBySide('credit_account_id', $from, $to);

        $accounts = Account::reportable(
            Account::whereIn('group', [AccountGroup::Revenues->value, AccountGroup::Expenses->value])->orderBy('code')->get(),
            $debitTotals,
            $creditTotals,
        );

        $revenues = [];
        $costOfServices = [];
        $doctorFees = [];
        $operatingExpenses = [];

        $totalRevenue = 0.0;
        $totalCost = 0.0;
        $totalDoctorFees = 0.0;
        $totalOperating = 0.0;

        foreach ($accounts as $account) {
            $debits = (float) ($debitTotals[$account->id] ?? 0);
            $credits = (float) ($creditTotals[$account->id] ?? 0);

            $balance = $account->group === AccountGroup::Revenues
                ? $credits - $debits
                : $debits - $credits;

            // Skip parent/summary accounts (no direct movements, balance = 0)
            if ($balance == 0.0 && $debits == 0.0 && $credits == 0.0) {
                continue;
            }

            $row = ['code' => $account->code, 'name' => $account->name, 'balance' => $balance];

            if ($account->group === AccountGroup::Revenues) {
                $revenues[] = $row;
                // Credits − debits: contra-revenue (4910 discounts / 4920 refunds) is already negative here.
                $totalRevenue += $balance;
            } elseif (in_array($account->code, AccountCode::costOfServiceCodes())) {
                $costOfServices[] = $row;
                $totalCost += $balance;
            } elseif (in_array($account->code, AccountCode::doctorFeeCodes())) {
                $doctorFees[] = $row;
                $totalDoctorFees += $balance;
            } else {
                $operatingExpenses[] = $row;
                $totalOperating += $balance;
            }
        }

        $grossProfit = $totalRevenue - $totalCost;
        $netBeforeTax = $grossProfit - $totalDoctorFees - $totalOperating;
        $tax = max(0, round($netBeforeTax * self::TAX_RATE, 2));
        $netIncome = $netBeforeTax - $tax;

        return [
            'revenues' => $revenues,
            'costOfServices' => $costOfServices,
            'doctorFees' => $doctorFees,
            'operatingExpenses' => $operatingExpenses,
            'totalRevenue' => $totalRevenue,
            'totalCost' => $totalCost,
            'grossProfit' => $grossProfit,
            'totalDoctorFees' => $totalDoctorFees,
            'totalOperating' => $totalOperating,
            'netBeforeTax' => $netBeforeTax,
            'tax' => $tax,
            'netIncome' => $netIncome,
            // Keep for backward compatibility with any existing callers
            'expenses' => array_merge($costOfServices, $doctorFees, $operatingExpenses),
            'totalExpense' => $totalCost + $totalDoctorFees + $totalOperating,
        ];
    }

    /** @return Collection<string, float> account id => summed amount */
    private function sumsBySide(string $column, ?string $from, ?string $to): Collection
    {
        return DB::table('journal_entries')
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->groupBy($column)
            ->selectRaw("{$column} as account_id, SUM(amount) as total")
            ->pluck('total', 'account_id');
    }
}
