<?php

namespace Modules\Doctor\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostDoctorPaymentAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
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
 * its journal entry is reversed with its original amount (a cash payout's
 * treasury outflow follows the reversal via CashTreasuryMirror), the dues
 * it settled go back to pending, and the period's debt deduction follows
 * what is still paid. The payout stays as history.
 */
class CancelDoctorPaymentAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly SettleDoctorEntitlementsAction $settleDoctorEntitlements,
        private readonly PostDoctorDebtDeductionAction $postDoctorDebtDeduction,
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @param  bool  $fromTreasury  the treasury voucher the payout came from is being edited or deleted
     *
     * @throws ValidationException when the payout is already cancelled, or came from a treasury voucher
     */
    public function execute(DoctorPayment $payment, bool $fromTreasury = false): void
    {
        DB::transaction(function () use ($payment, $fromTreasury): void {
            $payment = DoctorPayment::withTrashed()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->trashed()) {
                throw ValidationException::withMessages(['payment' => 'هذه الدفعة ملغاة بالفعل.']);
            }

            if ($payment->isFromTreasuryVoucher() && ! $fromTreasury) {
                throw ValidationException::withMessages([
                    'payment' => 'هذه الدفعة مسجلة من إيصال صرف خزينة — تُلغى بتعديل/حذف الإيصال من شاشة الخزينة.',
                ]);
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
