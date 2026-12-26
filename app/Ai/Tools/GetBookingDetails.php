<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Concerns\PresentsBookings;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Services\DoctorClaimsService;
use Stringable;

class GetBookingDetails implements RequiresPermission, Tool
{
    use AuthorizesTool, PresentsBookings;

    public function permissions(): array
    {
        return ['booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return the full details of one booking by its ID or its file number: patient, service, doctor, status, insurance company and claim status, delegated/anesthesia doctors and — if the user may see prices — amounts.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'booking_id' => ['nullable', 'string'],
            'file_no' => ['nullable', 'string', 'max:50'],
        ]);

        if (blank($data['booking_id'] ?? null) && blank($data['file_no'] ?? null)) {
            return $this->error('حدد الحجز عبر booking_id أو file_no.');
        }

        $booking = Booking::query()
            ->with(['doctor:id,name', 'insuranceCompany:id,name', 'insuranceClaim'])
            ->when(
                filled($data['booking_id'] ?? null),
                fn ($q) => $q->whereKey($data['booking_id']),
                fn ($q) => $q->where('file_no', $data['file_no'])->latest('visit_date')->latest('created_at'),
            )
            ->first();

        if (! $booking) {
            return $this->error('لم يتم العثور على الحجز.');
        }

        $withAmounts = $this->canSeePrices();

        $details = $this->bookingRow($booking, $withAmounts) + [
            'patient_phone' => $booking->patient_phone,
            'national_id' => $booking->national_id,
            'patient_age' => $booking->patient_age,
            'eye_side' => $booking->eye_side?->value,
            'insurance_company' => $booking->insuranceCompany?->name,
            'insurance_claim_status' => $booking->insuranceClaim?->status?->label(),
            'cancel_reason' => $booking->cancel_reason,
            'visit_note' => $booking->visit_note,
        ];

        $delegations = app(DoctorClaimsService::class)->delegationBreakdown($booking->id);

        if ($delegations !== []) {
            $details['delegated_doctors'] = array_map(fn (array $line): array => array_filter([
                'role' => $line['role_label'],
                'doctor' => $line['doctor_name'],
                'amount' => $withAmounts ? $line['amount'] : null,
            ], fn (mixed $value): bool => $value !== null), $delegations);
        }

        return $this->json(array_filter($details, fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'booking_id' => $schema->string()->nullable()->description('Booking ULID, if known.'),
            'file_no' => $schema->string()->nullable()->description('Booking file number.'),
        ];
    }
}
