<?php

namespace Modules\Booking\Services;

use App\Enums\Department;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Booking\Actions\EnsureBookingIsPaidAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\DTOs\BookingFilterData;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\InsuranceCompany;
use Modules\Booking\Models\Service;
use Modules\Booking\Repositories\Contracts\BookingRepositoryInterface;
use Modules\Booking\States\CancelledState;
use Modules\Booking\States\CompletedElectronicState;
use Modules\Booking\States\CompletedState;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\Models\PriceList;
use Modules\Insurance\States\DraftState;
use Modules\Insurance\States\SubmittedState;

class BookingService
{
    public function __construct(
        private readonly BookingRepositoryInterface $bookingRepository,
        private readonly MrnGeneratorService $mrnGenerator,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        private readonly EnsureBookingIsPaidAction $ensureBookingIsPaid,
    ) {}

    /** @return array{services: Collection, insuranceCompanies: Collection, priceLists: Collection, doctors: Collection} */
    public function getFormResources(): array
    {
        return [
            'services' => Service::select('id', 'code', 'name', 'dept', 'price', 'one_eye_price', 'both_eyes_price', 'ins_price', 'ins_one_eye_price', 'ins_both_eyes_price')->active()->orderBy('name')->get(),
            'insuranceCompanies' => InsuranceCompany::select('id', 'name', 'coverage_pct')->orderBy('name')->get(),
            'priceLists' => PriceList::select('id', 'name', 'ins_company_id', 'ins_coverage')
                ->where('is_active', true)
                ->with('items:price_list_id,service_id,price')
                ->orderBy('name')
                ->get(),
            'doctors' => Doctor::select('id', 'name', 'departments')->where('is_active', true)->orderBy('name')->get(),
        ];
    }

    public function list(BookingFilterData $filter): LengthAwarePaginator
    {
        return $this->bookingRepository->filterAndPaginate($filter);
    }

    public function findOrFail(string $id): Booking
    {
        return $this->bookingRepository->findOrFail($id);
    }

    public function create(BookingData $data, int $createdBy): Booking
    {
        $fileNo = $this->mrnGenerator->generate($data->nationalId);

        $booking = $this->bookingRepository->create([
            'file_no' => $fileNo,
            'patient_name' => $data->patientName,
            'patient_phone' => $data->patientPhone,
            'patient_address' => $data->patientAddress,
            'patient_age' => $data->patientAge,
            'national_id' => $data->nationalId,
            'gender' => $data->gender,
            'kinship_degree' => $data->kinshipDegree,
            'dept' => $data->dept,
            'service_id' => $data->serviceId,
            'service_name' => $data->serviceName,
            'doctor_id' => $data->doctorId,
            'ins_company_id' => $data->insCompanyId,
            'visit_date' => $data->visitDate,
            'visit_time' => $data->visitTime,
            'price' => $data->price,
            'discount' => $data->discount,
            'ins_amount' => $data->insAmount,
            'paid_amount' => $data->paidAmount,
            'pay_method' => $data->payMethod,
            'pay_status' => $this->resolvePayStatus($data, $data->paidAmount, null),
            'status' => $data->status,
            'visit_note' => $data->visitNote,
            'eye_side' => $data->eyeSide,
            'analysis_type' => $data->analysisType,
            'analysis_notes' => $data->analysisNotes,
            'created_by' => $createdBy,
        ]);

        $this->syncServices($booking, $data);

        return $booking;
    }

    /**
     * Persists the multi-service line items for departments that allow
     * selecting more than one service per booking (currently: Labs).
     * No-op when the request only carried a single service.
     */
    private function syncServices(Booking $booking, BookingData $data): void
    {
        if (empty($data->services) && $data->dept !== Department::Labs) {
            return;
        }

        $booking->services()->delete();

        foreach ($data->services as $line) {
            $booking->services()->create([
                'service_id' => $line['service_id'],
                'service_name' => $line['service_name'],
                'price' => $line['price'],
            ]);
        }
    }

    /**
     * The payment status follows the collected amount, never the client's
     * say-so. Nothing collected never turns a booking paid by itself: only a
     * new booking whose net due is 0 may be created paid, and an edit only
     * keeps a booking that was already closed out (written off from the pay
     * screen, with nothing or only a part collected) as paid.
     */
    private function resolvePayStatus(BookingData $data, float $paidAmount, ?Booking $current): PayStatus
    {
        $netDue = $this->netDue($data);

        if ($paidAmount <= 0) {
            $isClosedOut = $current === null
                ? $netDue <= 0 && $data->payStatus === PayStatus::Paid
                : $current->pay_status === PayStatus::Paid && (float) $current->paid_amount <= 0;

            return $isClosedOut ? PayStatus::Paid : PayStatus::Unpaid;
        }

        if ($current !== null
            && $current->pay_status === PayStatus::Paid
            && round($paidAmount, 2) === round((float) $current->paid_amount, 2)
            && ! $this->wasCollectedInFull($current)) {
            return PayStatus::Paid;
        }

        return $paidAmount >= $netDue ? PayStatus::Paid : PayStatus::Partial;
    }

    private function netDue(BookingData $data): float
    {
        return round(max(0.0, $data->price - $data->discount - $data->insAmount), 2);
    }

    /**
     * A booking collected in full stays collected in full when its net due is
     * corrected: when the edit leaves the collected amount as it was, it
     * follows the new net due (an extra collection or a refund), and the
     * revenue / doctor's dues are re-synced to it.
     */
    private function resolvePaidAmountOnUpdate(BookingData $data, Booking $current): float
    {
        $storedPaid = round((float) $current->paid_amount, 2);
        $paidAmountUntouched = round($data->paidAmount, 2) === $storedPaid;
        $isNetDueChanged = $this->netDue($data) !== round($current->net_amount, 2);

        if ($this->wasCollectedInFull($current) && $paidAmountUntouched && $isNetDueChanged) {
            return $this->netDue($data);
        }

        return $data->paidAmount;
    }

    /** Paid, and by the patient: a part-paid booking that was written off is not. */
    private function wasCollectedInFull(Booking $booking): bool
    {
        $paid = round((float) $booking->paid_amount, 2);

        return $booking->pay_status === PayStatus::Paid && $paid > 0 && $paid >= round($booking->net_amount, 2);
    }

    public function update(string $id, BookingData $data): Booking
    {
        $current = $this->bookingRepository->findOrFail($id);
        $paidAmount = $this->resolvePaidAmountOnUpdate($data, $current);
        $payStatus = $this->resolvePayStatus($data, $paidAmount, $current);

        // Judged on the edited figures: the same edit may record the payment.
        if (! $current->isCompleted() && (string) $data->status === CompletedState::$name) {
            $this->ensureBookingIsPaid->execute((clone $current)->forceFill([
                'price' => $data->price,
                'discount' => $data->discount,
                'ins_amount' => $data->insAmount,
                'pay_method' => $data->payMethod,
                'ins_company_id' => $data->insCompanyId,
                'pay_status' => $payStatus,
                'paid_amount' => $paidAmount,
                'dept' => $data->dept,
                'service_id' => $data->serviceId,
                'doctor_id' => $data->doctorId,
            ]));
        }

        $booking = $this->bookingRepository->update($id, [
            'patient_name' => $data->patientName,
            'patient_phone' => $data->patientPhone,
            'patient_address' => $data->patientAddress,
            'patient_age' => $data->patientAge,
            'national_id' => $data->nationalId,
            'gender' => $data->gender,
            'kinship_degree' => $data->kinshipDegree,
            'dept' => $data->dept,
            'service_id' => $data->serviceId,
            'service_name' => $data->serviceName,
            'doctor_id' => $data->doctorId,
            'ins_company_id' => $data->insCompanyId,
            'visit_date' => $data->visitDate,
            'visit_time' => $data->visitTime,
            'price' => $data->price,
            'discount' => $data->discount,
            'ins_amount' => $data->insAmount,
            'paid_amount' => $paidAmount,
            'pay_method' => $data->payMethod,
            'pay_status' => $payStatus,
            'status' => $data->status,
            'visit_note' => $data->visitNote,
            'eye_side' => $data->eyeSide,
            'analysis_type' => $data->analysisType,
            'analysis_notes' => $data->analysisNotes,
        ]);

        $this->syncServices($booking, $data);

        return $booking;
    }

    public function getArchive(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return Booking::query()
            ->with('doctor:id,name')
            ->whereIn('status', [CompletedState::$name, CompletedElectronicState::$name, CancelledState::$name])
            ->when($filters['search'] ?? null, function ($q, $v) {
                $q->where(function ($iq) use ($v) {
                    $iq->where('patient_name', 'like', "%{$v}%")
                        ->orWhere('file_no', 'like', "%{$v}%");
                });
            })
            ->when($filters['dept'] ?? null, fn ($q, $v) => $q->where('dept', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', '<=', $v))
            ->orderByDesc('visit_date')
            ->paginate($perPage);
    }

    public function getPatientFile(string $fileNo): Collection
    {
        return Booking::query()
            ->with(['doctor', 'service', 'clinicSheet', 'diagnosticResults', 'surgery', 'insuranceClaim.company'])
            ->where('file_no', $fileNo)
            ->orderByDesc('visit_date')
            ->get();
    }

    public function recordPayment(string $id, array $data): Booking
    {
        $booking = Booking::findOrFail($id);

        $isInsurance = $data['pay_method'] === PayMethod::Insurance->value;
        $insAmount = $isInsurance ? (float) ($data['ins_amount'] ?? 0) : 0;
        $discount = (float) ($data['discount'] ?? 0);

        $totalPaid = (float) $data['amount_paid'];
        $netDue = max(0.0, $booking->price - $discount - $insAmount);

        $payStatus = $totalPaid >= $netDue
            ? PayStatus::Paid
            : ($totalPaid > 0 ? PayStatus::Partial : PayStatus::Unpaid);

        $booking->update([
            'paid_amount' => $totalPaid,
            'pay_status' => $payStatus,
            'pay_method' => $data['pay_method'],
            'ins_company_id' => $isInsurance ? ($data['ins_company_id'] ?? null) : null,
            'insurance_decision' => $isInsurance ? 'issued' : 'not_required',
            'ins_amount' => $insAmount,
            'discount' => $discount,
        ]);

        if ($isInsurance && ! empty($data['ins_company_id']) && empty($data['is_uncovered'])) {
            $this->upsertInsuranceClaim($booking, $data, $insAmount, $discount);
        }

        return $booking;
    }

    private function upsertInsuranceClaim(Booking $booking, array $data, float $insAmount, float $discount): void
    {
        $patientShare = max(0, $booking->price - $discount - $insAmount);

        $claim = InsuranceClaim::firstOrNew(['booking_id' => $booking->id]);

        $claim->fill([
            'insurance_company_id' => $data['ins_company_id'],
            'service_id' => $booking->service_id,
            'patient_name' => $booking->patient_name,
            'file_no' => $booking->file_no,
            'service_name' => $booking->service_name ?? '',
            'invoice_amount' => $booking->price,
            'discount' => $discount,
            'insurance_share' => $insAmount,
            'patient_share' => $patientShare,
            'service_date' => $booking->visit_date,
        ]);

        if (! $claim->exists) {
            $claim->claim_date = today()->toDateString();
            $claim->status = DraftState::class;
            $claim->created_by = $data['created_by'] ?? null;
        }

        $claim->save();

        // Guide §2.3 (1أ): the claim's revenue + receivable follow it from the service day.
        if ($claim->status instanceof DraftState || $claim->status instanceof SubmittedState) {
            $this->autoPostInsuranceClaim->recognize($claim);
        }
    }
}
