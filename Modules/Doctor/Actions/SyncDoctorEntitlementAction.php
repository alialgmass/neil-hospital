<?php

namespace Modules\Doctor\Actions;

use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Actions\AutoPostInsuranceDoctorCashPaymentAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Enums\EntitlementSource;
use Modules\Doctor\Enums\EntitlementStatus;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Doctor\Services\DoctorShareLookup;
use Modules\Insurance\Services\InsuranceRevenueService;

/**
 * Keeps a booking's doctor entitlement (مستحق الطبيب) — and its matching
 * doctor-payable accrual — in sync with the booking.
 *
 * A pending entitlement exists only while the booking is an insurance/contract
 * deal with a doctor and a resolvable per-service fee. Anything else clears the
 * pending entitlement and reverses its accrual. A settled entitlement is never
 * touched here.
 */
class SyncDoctorEntitlementAction
{
    public function __construct(
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly AutoPostInsuranceDoctorCashPaymentAction $autoPostInsuranceDoctorCash,
        private readonly JournalService $journalService,
        private readonly SyncDelegatedDoctorEntitlementAccrualAction $syncDelegatedAccrual,
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly InsuranceRevenueService $insuranceRevenue,
    ) {}

    public function execute(Booking $booking): void
    {
        // Delegated/anesthesia doctors accrue independently of the primary
        // doctor's entitlement (see SyncDelegatedDoctorEntitlementAccrualAction),
        // but their declared amount is always subtracted from the primary
        // doctor's own share below.
        $this->syncDelegatedAccrual->execute($booking);

        $existing = DoctorEntitlement::where('booking_id', $booking->id)->first();

        if ($existing && $existing->status === EntitlementStatus::Settled) {
            session()->flash('warning', 'مستحق الطبيب لهذا الحجز تم تسويته بالفعل ولم يتم تعديله.');

            $this->ensureSettledAccrual($booking, $existing);

            return;
        }

        $source = EntitlementSource::fromPayMethod($booking->pay_method);
        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;

        // Labs insurance cases: no entitlement/accrual until the claim is
        // settled; UpdateInsuranceClaimAction re-runs this once it is paid.
        if ($this->doctorClaimsService->isDuesDeferredUntilClaimSettled($booking)) {
            $this->clearPending($existing);
            $this->reverseAccrual($booking);

            return;
        }

        if ($source === null || $doctor === null || $booking->service_id === null) {
            $this->clearPending($existing);
            $this->reverseAccrual($booking);

            return;
        }

        $amount = $this->resolveFee($booking, $doctor);
        $amount = $amount !== null ? max(0.0, round($amount - $this->delegatedTotal($booking->id), 2)) : null;

        if ($amount === null || $amount <= 0) {
            $this->clearPending($existing);
            $this->reverseAccrual($booking);
            session()->flash('warning', 'تم حفظ الحجز دون إنشاء مستحق للطبيب — لم يتم تحديد أتعاب الطبيب لهذه الخدمة.');

            return;
        }

        DoctorEntitlement::updateOrCreate(
            ['booking_id' => $booking->id],
            [
                'doctor_id' => $booking->doctor_id,
                'service_id' => $booking->service_id,
                'amount' => $amount,
                'source' => $source,
                'status' => EntitlementStatus::Pending,
            ],
        );

        $this->syncAccrual($booking, $doctor, $amount, $source);
    }

    /**
     * Sum of this booking's delegated/anesthesia doctors' declared fees —
     * never paid twice to the primary doctor. See
     * DoctorClaimsService::delegatedTotal() for the cash-flow counterpart.
     */
    private function delegatedTotal(string $bookingId): float
    {
        return (float) BookingDoctorDelegation::where('booking_id', $bookingId)
            ->where('status', '!=', DelegationStatus::Void->value)
            ->sum('amount');
    }

    /**
     * Void a booking's pending entitlement outright and reverse its accrual —
     * used when the booking is cancelled. A settled entitlement is left as-is.
     */
    public function voidFor(Booking $booking): void
    {
        $existing = DoctorEntitlement::where('booking_id', $booking->id)->first();

        if ($existing?->status === EntitlementStatus::Settled) {
            return;
        }

        $this->clearPending($existing);
        $this->reverseAccrual($booking);
    }

    /**
     * The booking is about to be hard-deleted: reverse any accrual, drop
     * non-settled entitlements, and leave a settled one behind (its booking_id
     * is nulled by the FK) as an audit record.
     */
    public function onBookingDeleted(Booking $booking): void
    {
        if (DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', EntitlementStatus::Settled)
            ->exists()) {
            return;
        }

        $this->reverseAccrual($booking);

        DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', '!=', EntitlementStatus::Settled->value)
            ->delete();
    }

    /**
     * The doctor's fee for this specific service: the per-doctor pivot fee,
     * falling back to the service's default doctor fee. Never the service price.
     */
    private function resolveFee(Booking $booking, Doctor $doctor): ?float
    {
        $pivotFee = $doctor->feeForService($booking->service_id);

        if ($pivotFee !== null) {
            return $pivotFee;
        }

        $default = Service::whereKey($booking->service_id)->value('default_dr_fee');
        $fee = $default !== null ? (float) $default : null;

        // Insurance cases with no fee set for the doctor or the service take
        // the center's default insurance fee rather than nothing.
        if (($fee === null || $fee <= 0) && $booking->pay_method === PayMethod::Insurance) {
            return DoctorShareLookup::insuranceDefaultFee() ?? $fee;
        }

        return $fee;
    }

    private function clearPending(?DoctorEntitlement $existing): void
    {
        if ($existing && $existing->status === EntitlementStatus::Pending) {
            $existing->update(['status' => EntitlementStatus::Void]);
        }
    }

    /**
     * Post the doctor's accrual for the current entitlement amount,
     * reversing any earlier accrual for this booking first. A no-op when the
     * accrual for this exact amount is already live.
     *
     * Insurance bookings accrue the fixed fee to 5130 via
     * AutoPostInsuranceDoctorCashPaymentAction (Dr 5130 / Cr doctor 22xx);
     * contract bookings use the regular accrual (Dr 5110/5120 / Cr 22xx).
     * Either way the till is only credited when the doctor is paid.
     */
    /**
     * An insurance entitlement paid out before its booking was completed is
     * already settled, but its accrual (Dr 5130 / Cr the doctor's payable) is
     * only allowed on completion — post it then at the frozen settled amount,
     * otherwise the payout leaves the doctor's account in debit forever.
     */
    public function ensureSettledAccrual(Booking $booking, DoctorEntitlement $entitlement): void
    {
        $doctor = Doctor::find($entitlement->doctor_id);
        $amount = (float) $entitlement->amount;

        // A settled contract fee was accrued before it could be paid out.
        if ($doctor === null || $amount <= 0 || $entitlement->source !== EntitlementSource::Insurance) {
            return;
        }

        if ($this->liveAccruals($booking)->exists()) {
            return;
        }

        $this->syncAccrual($booking, $doctor, $amount, $entitlement->source);
    }

    private function syncAccrual(Booking $booking, Doctor $doctor, float $amount, EntitlementSource $source): void
    {
        // Contract fees used to accrue at booking: one already in the ledger
        // still follows an edit, but none is added before completion.
        if (! $booking->canAccrueDoctorDues()
            && ($source !== EntitlementSource::Contract || $this->liveAccruals($booking)->doesntExist())) {
            return;
        }

        $key = $this->idempotencyKey($booking, $amount, $source);

        // The same amount may be posted again after it was reversed (a fee
        // changed and changed back): `{key}`, then `{key}:r1`, `{key}:r2`…
        $postings = JournalEntry::where(fn (Builder $query) => $query
            ->where('idempotency_key', $key)
            ->orWhere('idempotency_key', 'like', "{$key}:r%"));

        if ((clone $postings)->whereNull('reversed_at')->exists()) {
            return;
        }

        $earlierPostings = $postings->count();
        $key .= $earlierPostings > 0 ? ":r{$earlierPostings}" : '';

        $this->reverseAccrual($booking);

        if ($source === EntitlementSource::Insurance && ! $this->insuranceRevenue->isFundedByPatient($booking)) {
            $this->autoPostInsuranceDoctorCash->execute(
                amount: $amount,
                doctorId: $doctor->id,
                doctorName: $doctor->name,
                reference: $booking->file_no,
                date: $booking->visit_date?->toDateString(),
                idempotencyKey: $key,
            );

            return;
        }

        $this->autoPostDoctorDues->execute(
            dept: $booking->dept,
            amount: $amount,
            doctorId: $doctor->id,
            doctorName: $doctor->name,
            reference: $booking->file_no,
            date: $booking->visit_date?->toDateString(),
            idempotencyKey: $key,
        );
    }

    /** @return Builder<JournalEntry> */
    private function liveAccruals(Booking $booking): Builder
    {
        return JournalEntry::where('reference', $booking->file_no)
            ->whereIn('source', [JournalSource::DOCTOR_SHIFT->value, JournalSource::INSURANCE_DOCTOR_PAYMENT->value])
            ->where('idempotency_key', 'like', 'doctor_entitlement:%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id');
    }

    private function reverseAccrual(Booking $booking): void
    {
        $this->liveAccruals($booking)
            ->get()
            ->each(fn (JournalEntry $entry) => $this->journalService->reverse(
                entry: $entry,
                reversalSource: $entry->source === JournalSource::INSURANCE_DOCTOR_PAYMENT ? JournalSource::REVERSAL : JournalSource::DOCTOR_SHIFT,
                reference: $booking->file_no,
                description: "عكس مستحق الطبيب: {$booking->file_no}",
                date: $booking->visit_date?->toDateString(),
            ));
    }

    private function idempotencyKey(Booking $booking, float $amount, EntitlementSource $source): string
    {
        return "doctor_entitlement:{$source->value}:{$booking->id}:".number_format($amount, 2, '.', '');
    }
}
