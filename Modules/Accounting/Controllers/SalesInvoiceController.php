<?php

namespace Modules\Accounting\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Booking\Actions\ReleaseInsuranceClaimAction;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\InsuranceCompany;
use Modules\Booking\Services\BookingService;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\Services\InsuranceCoverageService;

class SalesInvoiceController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly InsuranceCoverageService $insuranceCoverage,
    ) {}

    public function show(string $bookingId): Response
    {
        $booking = Booking::with('doctor')->findOrFail($bookingId);

        return Inertia::render('accounting/SalesInvoice', [
            'booking' => $booking,
            'insuranceCompanies' => InsuranceCompany::select('id', 'name', 'coverage_pct')->orderBy('name')->get(),
        ]);
    }

    public function store(
        Request $request,
        ResyncBookingAccountingAction $resyncBookingAccounting,
        ReleaseInsuranceClaimAction $releaseInsuranceClaim,
    ): RedirectResponse {
        $data = $request->validate([
            'booking_id' => 'required|string|exists:bookings,id',
            'amount_paid' => 'required|numeric|min:0',
            'pay_method' => 'required|in:cash,card,transfer,insurance',
            'ins_company_id' => 'nullable|required_if:pay_method,insurance|string|exists:insurance_companies,id',
            'ins_amount' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
        ], [
            'ins_company_id.required_if' => 'يجب اختيار شركة التأمين.',
        ]);

        $data['created_by'] = $request->user()->id;

        $previous = $this->bookingService->findOrFail($data['booking_id']);
        $leavesInsurer = $data['pay_method'] !== PayMethod::Insurance->value && filled($previous->ins_company_id);

        if ($leavesInsurer) {
            $releaseInsuranceClaim->assertReleasable($previous);
        }

        // A service the insurer does not cover is the patient's to pay: no claim.
        $isUncovered = $data['pay_method'] === PayMethod::Insurance->value
            && $this->insuranceCoverage->isUncovered($data['ins_company_id'], $previous->service_id)
            && InsuranceClaim::where('booking_id', $previous->id)->doesntExist();

        $booking = $this->bookingService->recordPayment($data['booking_id'], [
            ...$data,
            ...($isUncovered ? ['ins_amount' => 0, 'is_uncovered' => true] : []),
        ]);

        if ($leavesInsurer) {
            $releaseInsuranceClaim->execute($booking);
            $this->insuranceCoverage->dropCashDue($booking);
        } elseif ($isUncovered) {
            $this->insuranceCoverage->syncCashDue($booking);
        }

        // Same posting as an edit that records money: revenue, the
        // development fund and the doctor's dues.
        $resyncBookingAccounting->execute(
            $booking,
            isFirstCollection: $previous->pay_status === PayStatus::Unpaid && (float) $booking->paid_amount > 0,
            previous: $previous,
        );

        return redirect()->route('booking.receipt', $booking->id)->with('success', 'تم إصدار الفاتورة بنجاح.');
    }
}
