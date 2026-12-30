<?php

namespace Modules\Booking\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Services\BookingPriceResolver;
use Modules\Doctor\Actions\PostDelegatedDoctorDuesForPaymentAction;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Insurance\Services\InsuranceCoverageService;

class PayBookingController extends Controller
{
    public function __construct(
        private readonly AutoPostBookingPaymentAction $autoPostAction,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly PostDelegatedDoctorDuesForPaymentAction $postDelegatedDues,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly BookingPriceResolver $bookingPriceResolver,
        private readonly InsuranceCoverageService $insuranceCoverage,
    ) {}

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'paid_amount' => ['required', 'numeric', 'min:0'],
            'pay_method' => ['required', Rule::enum(PayMethod::class)],
        ], [
            'paid_amount.required' => 'المبلغ المدفوع مطلوب.',
            'paid_amount.numeric' => 'المبلغ المدفوع يجب أن يكون رقماً.',
            'paid_amount.min' => 'المبلغ المدفوع يجب أن يكون 0 على الأقل.',
            'pay_method.required' => 'طريقة الدفع مطلوبة.',
            'pay_method' => 'طريقة الدفع غير صالحة.',
        ]);

        $paymentAmount = (float) $data['paid_amount'];
        $tender = PayMethod::from($data['pay_method']);

        // Paying 0: the patient isn't collecting anything on this booking —
        // instead of leaving it unpaid forever, the hospital's expected
        // dues transfer to the doctor as debt.
        if ($paymentAmount === 0.0) {
            return $this->writeOffAsDoctorDebt($id, $tender);
        }

        // The row is locked while the payment is added to it, so two
        // submissions of the same payment can't both count.
        $booking = DB::transaction(fn (): Booking => $this->collect(
            Booking::whereKey($id)->lockForUpdate()->firstOrFail(), $paymentAmount, $tender,
        ))->fresh();

        // The collection screen asks for the same money.
        $this->insuranceCoverage->refreshCashDue($booking);

        // On an insurance / contract booking the money still came in by some
        // means: cash unless the screen said otherwise.
        $this->autoPostAction->execute($booking, $paymentAmount, $tender->isThirdParty() ? PayMethod::Cash : $tender);
        $this->autoPostDevelopmentFee->execute($booking);

        $this->accrueDoctorDues($booking);
        $this->postDelegatedDues->execute($booking);

        // What is still uncollected is on the doctor (SyncDoctorDebtAction).
        $this->syncBookingDoctorDues->execute($booking->fresh());

        return back()->with('success', "تم تسجيل دفعة {$paymentAmount} ج بنجاح.");
    }

    /**
     * Add the payment to the booking.
     *
     * @throws ValidationException
     */
    private function collect(Booking $booking, float $paymentAmount, PayMethod $tender): Booking
    {
        $isThirdPartyDeal = $booking->pay_method->isThirdParty();

        if ($tender->isThirdParty() && ! $isThirdPartyDeal) {
            throw ValidationException::withMessages([
                'pay_method' => 'الدفع هنا للي المريض دفعه بس (كاش / شبكة / تحويل). لتحويل الحجز لتأمين أو تعاقد عدّل بيانات الحجز.',
            ]);
        }

        // The agreed price is a commercial term, fixed when the booking is
        // created/edited. It must not be rewritten by a payment: doing so
        // inflated the price on every partial payment, and — because netDue
        // used to be derived from the payment itself — compared 3,000 >= 3,000
        // and marked a 10,000 booking fully paid.
        //
        // A booking saved without a price (0) is the one legitimate exception:
        // the amount collected establishes it. Prefer the linked service's
        // price as the authority when the row itself carries none, so a
        // multi-instalment collection still accumulates against the real
        // figure instead of being capped at the first instalment.
        $bookingPrice = (float) $booking->price;
        $servicePrice = $booking->service_id
            ? (float) ($this->bookingPriceResolver->catalogPriceFor(
                $booking->service_id,
                $booking->eye_side?->value,
                $booking->pay_method?->value,
                $booking->ins_company_id,
            ) ?? 0)
            : 0.0;
        $agreedPrice = $bookingPrice > 0 ? $bookingPrice : $servicePrice;
        $isUnpriced = $agreedPrice <= 0;
        $effectivePrice = $isUnpriced ? $paymentAmount : $agreedPrice;

        // What the patient owes. Paying more than what is left is allowed,
        // but not on a booking that is already settled: that is the same
        // payment submitted twice.
        $netDue = max(0.0, $effectivePrice - (float) $booking->discount - (float) $booking->ins_amount);
        $alreadyPaid = (float) $booking->paid_amount;

        if ($booking->pay_status === PayStatus::Paid && $alreadyPaid > 0 && $alreadyPaid >= $netDue) {
            throw ValidationException::withMessages([
                'paid_amount' => 'الحجز مسدد بالكامل بالفعل — لم يتم تسجيل الدفعة.',
            ]);
        }

        $newPaidTotal = $alreadyPaid + $paymentAmount;

        $payStatus = $newPaidTotal >= $netDue ? PayStatus::Paid : PayStatus::Partial;

        $booking->update([
            // Persist the price only when the row was missing one — the
            // service figure when there is one, otherwise what was collected.
            ...($bookingPrice > 0 ? [] : ['price' => $isUnpriced ? $paymentAmount : $agreedPrice]),
            'paid_amount' => $newPaidTotal,
            // Insurance / contract is the booking's deal, not how the patient
            // paid their share: overwriting it voided the doctor's entitlement.
            'pay_method' => $isThirdPartyDeal ? $booking->pay_method : $tender,
            'pay_status' => $payStatus,
        ]);

        return $booking;
    }

    private function accrueDoctorDues(Booking $booking): void
    {
        $newPaidTotal = (float) $booking->paid_amount;

        if ($booking->doctor_id && $booking->canAccrueDoctorDues()) {
            $doctor = Doctor::find($booking->doctor_id);

            if ($doctor) {
                // Dues are posted in full: the doctor's debt has its own
                // entry (SyncDoctorDebtAction), never netted off here.
                $drShare = $this->shareForThisPayment($doctor, $booking, $newPaidTotal);

                // Surgery: accrued once, net of supplies, on completion
                // (SyncBookingDoctorDuesAction) — never gross-then-reversed.
                if ($drShare > 0 && ! $booking->defersDoctorDuesUntilCompletion()) {
                    $this->autoPostDoctorDues->execute(
                        dept: $booking->dept,
                        amount: $drShare,
                        doctorId: $doctor->id,
                        doctorName: $doctor->name,
                        reference: $booking->file_no,
                        date: $booking->visit_date->toDateString(),
                        idempotencyKey: "doctor_dues:{$booking->file_no}:{$newPaidTotal}",
                    );
                }
            }
        }
    }

    /**
     * Explicitly record that nothing will be collected on this booking: the
     * booking closes out (pay_status → paid, nothing owed by the patient
     * anymore) and, for direct-pay methods, the cost the booking assigns
     * to the doctor (see DoctorClaimsService::uncollectedCost()) becomes
     * debt on the doctor instead — same rule
     * as an unpaid cash booking at creation, just triggered from the pay
     * screen. Third-party bookings (insurance/contract) never incur this
     * debt: their doctor fee already accrues independently through
     * SyncDoctorEntitlementAction regardless of patient payment.
     *
     * Works from Unpaid or Partial — whatever is still outstanding is what
     * becomes debt. Guarded against an already-closed (Paid) booking, so
     * resubmitting a 0 payment can never incur the same debt twice.
     */
    private function writeOffAsDoctorDebt(string $bookingId, PayMethod $tender): RedirectResponse
    {
        $booking = Booking::findOrFail($bookingId);

        if ($booking->pay_status === PayStatus::Paid) {
            return back()->with('error', 'لا يمكن تسجيل دفعة صفر — الحجز مسدد بالفعل.');
        }

        $booking->update([
            // Nothing was handed over now: what was collected earlier keeps its
            // method, and an insurance / contract deal stays what it is.
            'pay_method' => $booking->pay_method->isThirdParty() || $tender->isThirdParty() || (float) $booking->paid_amount > 0
                ? $booking->pay_method
                : $tender,
            'pay_status' => PayStatus::Paid,
        ]);

        // Books the debt on the doctor's account (SyncDoctorDebtAction);
        // cancelling or editing the booking later moves it.
        $this->syncBookingDoctorDues->execute($booking->fresh());
        $this->postDelegatedDues->execute($booking->fresh());

        return back()->with('success', 'تم تسجيل الحجز كغير محصَّل — أصبح المبلغ ديناً على الطبيب.');
    }

    /**
     * The doctor's share owed for this payment: their share of everything
     * collected so far (computed as one single payment, so the center's cut
     * is deducted exactly once) minus the dues already posted for this booking.
     *
     * Computing per instalment instead deducted the cut from the first
     * instalment only (capped at 0), so whatever was collected afterwards —
     * or a first instalment taken at booking creation — reached the doctor
     * in full, without the center's cut.
     */
    private function shareForThisPayment(Doctor $doctor, Booking $booking, float $newPaidTotal): float
    {
        $cumulativeShare = $this->doctorClaimsService->computeShareForPayment($doctor, $booking, $newPaidTotal, true);

        $postedDues = (float) JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', "doctor_dues:{$booking->file_no}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount');

        return max(0.0, round($cumulativeShare - $postedDues, 2));
    }
}
