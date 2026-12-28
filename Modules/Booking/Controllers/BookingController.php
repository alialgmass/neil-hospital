<?php

namespace Modules\Booking\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Accounting\Actions\ReverseBookingPaymentAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Booking\Actions\CreateBookingAction;
use Modules\Booking\Actions\UpdateBookingAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\DTOs\BookingFilterData;
use Modules\Booking\Exports\BookingsExport;
use Modules\Booking\Http\Requests\StoreBookingRequest;
use Modules\Booking\Http\Requests\UpdateBookingRequest;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Booking\Repositories\Contracts\BookingRepositoryInterface;
use Modules\Booking\Services\BookingService;
use Modules\Booking\Services\CallCenterService;
use Modules\Booking\States\CancelledState;
use Modules\Booking\States\CompletedElectronicState;
use Modules\Booking\States\CompletedState;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Insurance\States\ClosedState;
use Modules\Insurance\States\PaidState;
use Modules\MedicalRecord\Services\MedicalRecordDashboardService;
use Modules\Surgery\Services\SurgeryService;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class BookingController extends Controller
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly SurgeryService $surgeryService,
        private readonly CreateBookingAction $createAction,
        private readonly UpdateBookingAction $updateAction,
        private readonly BookingRepositoryInterface $bookingRepository,
        private readonly ActivityLogService $activityLog,
        private readonly CallCenterService $callCenter,
    ) {}

    public function index(): Response
    {
        $filter = BookingFilterData::fromArray(request()->all());
        $filterDate = request('date') ?? today()->toDateString();
        $formResources = $this->bookingService->getFormResources();

        return Inertia::render('booking/Index', [
            'bookings' => $this->bookingService->list($filter),
            'filters' => request()->only(['date', 'date_from', 'date_to', 'dept', 'status', 'pay_status', 'search']),
            'todayStats' => $this->bookingRepository->countByDeptForDate(today()->toDateString()),
            'services' => $formResources['services'],
            'insuranceCompanies' => $formResources['insuranceCompanies'],
            'priceLists' => $formResources['priceLists'],
            'doctors' => $formResources['doctors'],
            'orRooms' => $this->surgeryService->getOrRoomsForDate($filterDate),
            'today' => today()->toDateString(),
            // Call-center preliminary bookings waiting for reception to confirm.
            'preBookings' => request()->user()->can('booking.create')
                ? $this->callCenter->pendingForReception()
                : [],
        ]);
    }

    public function export()
    {
        $filter = BookingFilterData::fromArray(request()->all());

        $bookings = $this->bookingRepository->filteredAll($filter);

        return Excel::download(new BookingsExport($bookings), 'reservations.xlsx');
    }

    public function store(StoreBookingRequest $request): RedirectResponse
    {
        // Optional: the call-center preliminary booking this booking confirms.
        $preBookingId = $request->validate([
            'pre_booking_id' => ['nullable', 'string', 'exists:pre_bookings,id'],
        ])['pre_booking_id'] ?? null;

        $data = BookingData::fromArray($request->validated());
        // All-or-nothing: a refused posting (e.g. a guide rule) must not leave a half-created booking behind.
        $booking = DB::transaction(function () use ($data, $request, $preBookingId) {
            $booking = $this->createAction->execute($data, $request->user()->id);

            if ($preBookingId) {
                $this->callCenter->markConverted($preBookingId, $booking, $request->user()->id);
            }

            return $booking;
        });

        return redirect()->route('booking.index')
            ->with('success', "تم تسجيل الحجز بنجاح — {$booking->file_no}");
    }

    public function update(UpdateBookingRequest $request, string $id): RedirectResponse
    {
        $booking = $this->bookingRepository->findOrFail($id);
        $wasCompleted = $booking->status instanceof CompletedState || $booking->status instanceof CompletedElectronicState;

        if ($wasCompleted && ! $request->user()->can('booking.edit_completed')) {
            return back()->withErrors(['status' => 'لا يمكن تعديل حجز مكتمل.']);
        }

        $data = BookingData::fromArray($request->validated());
        $this->updateAction->execute($id, $data);

        if ($wasCompleted) {
            $this->activityLog->log(
                'edited_while_completed',
                'booking',
                $id,
                "تعديل حجز مكتمل: {$booking->file_no}",
            );
        }

        return back()->with('success', 'تم تحديث الحجز بنجاح.');
    }

    public function destroy(
        string $id,
        SyncDoctorEntitlementAction $syncDoctorEntitlement,
        AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        SyncDoctorDebtAction $syncDoctorDebt,
        ReverseBookingPaymentAction $reverseBookingPayment,
    ): RedirectResponse {
        $booking = $this->bookingRepository->findOrFail($id);

        // The money would leave the till with no record of who it went back to.
        if (! $booking->status instanceof CancelledState && (float) $booking->paid_amount > 0) {
            return back()->with('error', 'لا يمكن حذف حجز عليه مبلغ محصّل — ألغِ الحجز، أو عدّل المبلغ المدفوع إلى صفر أولاً.');
        }

        $claim = $booking->insuranceClaim;

        if ($claim?->status instanceof PaidState || $claim?->status instanceof ClosedState) {
            return back()->with('error', 'لا يمكن حذف حجز تم تحصيل مطالبة التأمين الخاصة به.');
        }

        $this->surgeryService->cancelByBooking($booking->id);
        $syncDoctorEntitlement->onBookingDeleted($booking);
        $syncDoctorDebt->release($booking);
        $reverseBookingPayment->execute($booking);

        $autoPostInsuranceClaim->reverseForBooking($booking->id, 'حذف الحجز');

        $this->bookingRepository->delete($id);

        return back()->with('success', 'تم حذف الحجز بنجاح.');
    }

    public function receipt(string $id): Response
    {
        $booking = $this->bookingService->findOrFail($id);

        return Inertia::render('booking/Receipt', [
            'booking' => $booking->load(['doctor:id,name', 'service:id,name']),
        ]);
    }

    public function barcode(string $id): Response
    {
        $booking = $this->bookingService->findOrFail($id);

        return Inertia::render('booking/Barcode', [
            'booking' => $booking->load(['doctor:id,name']),
        ]);
    }

    public function searchPatients(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json([]);
        }

        $matches = Booking::query()
            ->where('patient_name', 'like', "%{$term}%")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['file_no', 'patient_name', 'national_id', 'patient_phone', 'patient_address', 'patient_age', 'gender', 'kinship_degree']);

        $patients = $matches
            ->unique(fn (Booking $b) => $b->national_id ?: $b->file_no)
            ->take(10)
            ->map(fn (Booking $b) => [
                'file_no' => $b->file_no,
                'patient_name' => $b->patient_name,
                'national_id' => $b->national_id,
                'patient_phone' => $b->patient_phone,
                'patient_address' => $b->patient_address,
                'patient_age' => $b->patient_age,
                'gender' => $b->gender,
                'kinship_degree' => $b->kinship_degree?->value,
            ])
            ->values();

        return response()->json($patients);
    }

    public function patientFile(string $fileNo): Response
    {
        $bookings = $this->bookingService->getPatientFile($fileNo);
        $patient = $bookings->first();

        $bookings->each(function (Booking $booking) {
            $booking->media_files = $booking->getMedia('archive-files')->map(fn (Media $m) => [
                'id' => $m->id,
                'name' => $m->file_name,
                'url' => $m->getUrl(),
                'mime' => $m->mime_type,
                'size' => $m->human_readable_size,
            ]);
        });

        return Inertia::render('booking/PatientFile', [
            'file_no' => $fileNo,
            'transfer_services' => Service::active()
                ->whereIn('dept', ['surgery', 'lasik', 'laser'])
                ->orderBy('dept')
                ->orderBy('name')
                ->get(['id', 'name', 'dept']),
            'patient' => $patient ? [
                'name' => $patient->patient_name,
                'phone' => $patient->patient_phone,
                'address' => $patient->patient_address,
                'age' => $patient->patient_age,
                'file_no' => $patient->file_no,
                'national_id' => $patient->national_id,
                'gender' => $patient->gender,
                'kinship_degree' => $patient->kinship_degree?->value,
                'kinship_degree_label' => $patient->kinship_degree?->label(),
            ] : null,
            'bookings' => $bookings,
            'medical_record' => fn () => app(MedicalRecordDashboardService::class)->forBookings($bookings, request()->user()),
        ]);
    }
}
