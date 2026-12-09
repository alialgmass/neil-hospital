<?php

namespace Modules\Doctor\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Doctor\Actions\PostDoctorDebtDeductionAction;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Http\Requests\RecordDoctorPaymentRequest;
use Modules\Doctor\Services\DoctorClaimsService;

class DoctorClaimsController extends Controller
{
    public function __construct(
        private readonly DoctorClaimsService $claimsService,
        private readonly RecordDoctorPaymentAction $recordPayment,
        private readonly PostDoctorDebtDeductionAction $postDoctorDebtDeduction,
    ) {}

    public function index(): Response
    {
        $from = request('from');
        $to = request('to');

        return Inertia::render('doctors/Claims', [
            'summaries' => $this->claimsService->summarizeAll($from, $to),
            'claims' => null,
            'filters' => compact('from', 'to'),
        ]);
    }

    public function calculate(): Response
    {
        $doctorId = request('doctor_id');
        $from = request('from');
        $to = request('to');

        $claims = $doctorId ? $this->claimsService->calculateClaims($doctorId, $from, $to) : null;

        if ($claims !== null) {
            // Debt the period still has to book: offered as a zero-amount settlement when nothing is due in cash.
            $claims['unposted_debt'] = $from && $to
                ? $this->postDoctorDebtDeduction->unpostedDebt($doctorId, $from, $to)
                : 0.0;
        }

        return Inertia::render('doctors/Claims', [
            'summaries' => $this->claimsService->summarizeAll($from, $to),
            'claims' => $claims,
            'filters' => ['doctor_id' => $doctorId, 'from' => $from, 'to' => $to],
        ]);
    }

    public function pay(RecordDoctorPaymentRequest $request): RedirectResponse
    {
        $payment = $this->recordPayment->execute($request->validated(), capAtNetDue: true);

        return back()->with('success', (float) $payment->amount > 0
            ? 'تم تسجيل الدفعة بنجاح.'
            : 'تم ترحيل مديونية الطبيب عن الفترة إلى القيود (دفعة صفر).');
    }
}
