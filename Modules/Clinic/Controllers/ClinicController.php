<?php

namespace Modules\Clinic\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Booking\Models\Service;
use Modules\Clinic\Actions\RecordClinicSheetAction;
use Modules\Clinic\Actions\ReferPatientAction;
use Modules\Clinic\DTOs\ClinicSheetData;
use Modules\Clinic\Http\Requests\ReferPatientRequest;
use Modules\Clinic\Http\Requests\StoreClinicSheetRequest;
use Modules\Clinic\Services\ClinicService;

class ClinicController extends Controller
{
    public function __construct(
        private readonly ClinicService $clinicService,
        private readonly RecordClinicSheetAction $recordSheetAction,
        private readonly ReferPatientAction $referAction,
    ) {}

    public function index(): Response
    {
        return Inertia::render('clinic/Index', [
            'queue' => $this->clinicService->getTodaysQueue(request('date')),
            'date' => request('date', today()->toDateString()),
        ]);
    }

    public function show(string $bookingId): Response
    {
        ['booking' => $booking, 'history' => $history] = $this->clinicService->getPatientHistory($bookingId);

        return Inertia::render('clinic/Patient', [
            'booking' => $booking->load(['doctor:id,name', 'clinicSheet']),
            'history' => $history,
            'referral_services' => Service::active()
                ->whereIn('dept', ['labs', 'surgery', 'lasik', 'laser', 'pentacam'])
                ->orderBy('dept')
                ->orderBy('name')
                ->get(['id', 'name', 'dept', 'one_eye_price', 'both_eyes_price']),
        ]);
    }

    public function storeSheet(StoreClinicSheetRequest $request, string $bookingId): RedirectResponse
    {
        $data = ClinicSheetData::fromArray([
            ...$request->validated(),
            'booking_id' => $bookingId,
        ]);

        $sheet = $this->recordSheetAction->execute($data);
        $response = back()->with('success', 'تم تسجيل الكشف الطبي بنجاح.');

        return $sheet->booking->isAwaitingPayment()
            ? $response->with('warning', 'الحجز لم يكتمل لأن المريض لم يدفع بعد.')
            : $response;
    }

    public function refer(ReferPatientRequest $request, string $bookingId): RedirectResponse
    {
        $this->referAction->execute(
            bookingId: $bookingId,
            referralTo: $request->validated('referral_to'),
            referringUserId: $request->user()->id,
            createFollowUp: $request->boolean('create_follow_up'),
            serviceId: $request->validated('service_id'),
            eyeSide: $request->validated('eye_side'),
        );

        return back()->with('success', 'تم توجيه المريض بنجاح.');
    }
}
