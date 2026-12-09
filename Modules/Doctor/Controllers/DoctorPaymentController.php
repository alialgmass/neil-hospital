<?php

namespace Modules\Doctor\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Doctor\Actions\CancelDoctorPaymentAction;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorService;

class DoctorPaymentController extends Controller
{
    public function __construct(private readonly DoctorService $doctorService) {}

    public function index(): Response
    {
        return Inertia::render('doctors/Payments', [
            'payments' => $this->doctorService->payments(request()->only(['doctor_id', 'from', 'to'])),
            'doctors' => $this->doctorService->allActive(),
            'filters' => request()->only(['doctor_id', 'from', 'to']),
        ]);
    }

    /**
     * Cancel a payout recorded by mistake: reversed in the journal and the
     * treasury, kept as history.
     */
    public function destroy(DoctorPayment $payment, CancelDoctorPaymentAction $cancelPayment): RedirectResponse
    {
        $cancelPayment->execute($payment);

        return back()->with('success', 'تم إلغاء الدفعة وعكس قيدها وحركة الخزينة.');
    }
}
