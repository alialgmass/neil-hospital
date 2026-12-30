<?php

namespace Modules\Doctor\Actions;

use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;

/**
 * Keeps the delegated/anesthesia doctors' accruals of a direct-pay booking in
 * step with it — the counterpart, for booking_doctor_delegations rows, of the
 * primary doctor's dues. Each line is a flat fee (not derived from the paid
 * amount), accrued in full once the case has earned it
 * (Booking::accruesDelegatedDues()), whether the money came in at the desk,
 * on the pay screen or before the line was added.
 *
 * Idempotent: a line whose fee already stands in the ledger posts nothing.
 * Insurance / contract bookings are handled by
 * SyncDelegatedDoctorEntitlementAccrualAction.
 */
class PostDelegatedDoctorDuesForPaymentAction
{
    public function __construct(
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly JournalService $journalService,
    ) {}

    public function execute(Booking $booking): void
    {
        if ($booking->pay_method->isThirdParty()) {
            return;
        }

        $delegations = BookingDoctorDelegation::where('booking_id', $booking->id)
            ->where('status', '!=', DelegationStatus::Void)
            ->get();

        foreach ($delegations as $delegation) {
            if ($booking->accruesDelegatedDues()) {
                $this->accrue($booking, $delegation);
            } else {
                $this->release($booking, $delegation);
            }
        }
    }

    private function accrue(Booking $booking, BookingDoctorDelegation $delegation): void
    {
        $doctor = Doctor::find($delegation->doctor_id);

        if (! $doctor) {
            return;
        }

        if ($delegation->liveAccruals()->doesntExist()) {
            $keyPrefix = "doctor_dues:delegate:{$delegation->id}:";
            $earlierPostings = JournalEntry::where('idempotency_key', 'like', "{$keyPrefix}%")->count();
            $paidAmount = (float) $booking->paid_amount;

            $this->autoPostDoctorDues->execute(
                dept: $booking->dept,
                amount: (float) $delegation->amount,
                doctorId: $doctor->id,
                doctorName: $doctor->name,
                reference: $booking->file_no,
                date: $booking->visit_date->toDateString(),
                idempotencyKey: $keyPrefix.$paidAmount.($earlierPostings > 0 ? ":r{$earlierPostings}" : ''),
            );
        }

        $delegation->update(['status' => DelegationStatus::Settled]);
    }

    /** The money the fee was accrued on was taken back (the payment was edited to 0). */
    private function release(Booking $booking, BookingDoctorDelegation $delegation): void
    {
        $entries = $delegation->liveAccruals()->get();

        if ($entries->isEmpty()) {
            return;
        }

        foreach ($entries as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_SHIFT,
                reference: $booking->file_no,
                description: "عكس أتعاب تفويض/تخدير — لم يعد هناك محصّل على الحجز: {$booking->file_no}",
                date: $entry->date->toDateString(),
            );
        }

        $delegation->update(['status' => DelegationStatus::Pending]);
    }
}
