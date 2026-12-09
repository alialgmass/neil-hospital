<?php

namespace Modules\Doctor\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostDoctorPaymentAction;
use Modules\Accounting\Actions\ReverseTreasuryEntryAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Admin\Services\ActivityLogService;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Enums\EntitlementStatus;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Cancels a payout recorded by mistake (a duplicate, or more than was due):
 * its journal entry and treasury outflow are reversed with their original
 * amounts, the dues it settled go back to pending, and the period's debt
 * deduction follows what is still paid. The payout stays as history.
 */
class CancelDoctorPaymentAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly ReverseTreasuryEntryAction $reverseTreasuryEntry,
        private readonly SettleDoctorEntitlementsAction $settleDoctorEntitlements,
        private readonly PostDoctorDebtDeductionAction $postDoctorDebtDeduction,
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @throws ValidationException when the payout is already cancelled
     */
    public function execute(DoctorPayment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $payment = DoctorPayment::withTrashed()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->trashed()) {
                throw ValidationException::withMessages(['payment' => 'هذه الدفعة ملغاة بالفعل.']);
            }

            $doctor = Doctor::find($payment->doctor_id);
            $voucherNo = AutoPostDoctorPaymentAction::voucherNo($payment);
            $today = today()->toDateString();

            $entry = JournalEntry::where('idempotency_key', "doctor_payment:{$payment->id}")
                ->whereNull('reversed_at')
                ->first();

            if ($entry !== null) {
                $this->journalService->reverse(
                    entry: $entry,
                    reversalSource: JournalSource::DOCTOR_PAYMENT,
                    reference: (string) $payment->id,
                    description: JournalNarration::make('إلغاء صرف مستحقات طبيب', [
                        'الطبيب' => $doctor?->name,
                        'المبلغ' => JournalNarration::money($payment->amount),
                        'سند' => $voucherNo,
                        'تاريخ الصرف' => $payment->paid_at?->toDateString(),
                    ]),
                    date: $today,
                );
            }

            $outflow = $this->treasuryOutflow($payment, $voucherNo);

            if ($outflow !== null) {
                $this->reverseTreasuryEntry->execute($outflow);
            }

            $payment->forceFill(['cancelled_by' => auth()->id()])->save();
            $payment->delete();

            $this->resettle($payment->doctor_id);
            $this->syncDebtDeduction($payment);

            $this->activityLogService->log(
                action: 'cancel_payment',
                module: 'doctor',
                recordId: $payment->id,
                description: "إلغاء صرف مستحقات للدكتور {$doctor?->name}: {$payment->amount} ج",
            );
        });
    }

    /**
     * The payout's treasury outflow: by its voucher reference, or — for
     * payouts made before the reference was stored — by the voucher number
     * in its narration.
     */
    private function treasuryOutflow(DoctorPayment $payment, string $voucherNo): ?TreasuryEntry
    {
        return TreasuryEntry::query()
            ->where('source', JournalSource::DOCTOR_PAYMENT->value)
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->where(fn ($query) => $query
                ->where('reference_no', $voucherNo)
                ->orWhere('description', 'like', "%{$voucherNo}%"))
            ->first();
    }

    /**
     * Settlement is cumulative over all of the doctor's payouts, oldest dues
     * first: put every settled due back to pending and settle again on the
     * payouts that remain.
     */
    private function resettle(string $doctorId): void
    {
        DoctorEntitlement::where('doctor_id', $doctorId)
            ->where('status', EntitlementStatus::Settled)
            ->update(['status' => EntitlementStatus::Pending]);

        BookingDoctorDelegation::where('doctor_id', $doctorId)
            ->where('status', DelegationStatus::Settled)
            ->update(['status' => DelegationStatus::Pending]);

        $latest = DoctorPayment::where('doctor_id', $doctorId)->latest('paid_at')->first();

        if ($latest !== null) {
            $this->settleDoctorEntitlements->execute($latest);
        }
    }

    /**
     * The period's debt is booked at payout: while another payout of the
     * same period remains it stays, otherwise it is taken back.
     */
    private function syncDebtDeduction(DoctorPayment $payment): void
    {
        $stillPaid = $this->doctorClaimsService->paymentsForPeriod(
            $payment->doctor_id,
            $payment->period_from?->toDateString(),
            $payment->period_to?->toDateString(),
        )->exists();

        $this->postDoctorDebtDeduction->execute($payment, release: ! $stillPaid);
    }
}
