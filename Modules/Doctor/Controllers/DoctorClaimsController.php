<?php

namespace Modules\Doctor\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    /**
     * The most a payout for this doctor and period may be (the pay forms
     * check it before submitting; RecordDoctorPaymentAction enforces it).
     */
    public function netDue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'doctor_id' => ['required', 'string', 'exists:doctors,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        $claims = $this->claimsService->calculateClaims($data['doctor_id'], $from, $to);

        return response()->json([
            'net_due' => (float) $claims['net_due'],
            'unposted_debt' => $from && $to
                ? $this->postDoctorDebtDeduction->unpostedDebt($data['doctor_id'], $from, $to)
                : 0.0,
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
