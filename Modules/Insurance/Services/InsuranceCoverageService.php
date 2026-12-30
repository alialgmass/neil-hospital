<?php

namespace Modules\Insurance\Services;

use Modules\Booking\Models\Booking;
use Modules\Insurance\Models\PatientCashEntry;
use Modules\Insurance\Models\PriceList;

/**
 * Whether an insurer covers a service, and what the patient owes in cash when
 * it does not — shared by creating and editing a booking.
 */
class InsuranceCoverageService
{
    /** The insurer has active price lists and none of them carries the service. */
    public function isUncovered(?string $companyId, ?string $serviceId): bool
    {
        if (blank($companyId)) {
            return false;
        }

        $activeLists = PriceList::query()->where('ins_company_id', $companyId)->where('is_active', true);

        return (clone $activeLists)->exists()
            && (clone $activeLists)->whereHas('items', fn ($query) => $query->where('service_id', $serviceId))->doesntExist();
    }

    /**
     * What the patient still owes on the booking, as the collection screen
     * asks for it: one open due at most, gone once nothing is left. Collected
     * dues are never touched.
     */
    public function syncCashDue(Booking $booking): void
    {
        $remaining = round((float) $booking->price - (float) $booking->discount - (float) $booking->paid_amount, 2);

        if ($remaining <= 0) {
            $this->dropCashDue($booking);

            return;
        }

        $entry = PatientCashEntry::where('booking_id', $booking->id)->where('status', 'due')->first();

        $attributes = [
            'insurance_company_id' => $booking->ins_company_id,
            'description' => "خدمة غير مغطاة: {$booking->service_name}",
            'department' => $booking->dept->value,
            'amount' => $remaining,
            'entry_date' => $booking->visit_date,
        ];

        if ($entry !== null) {
            $entry->update($attributes);

            return;
        }

        PatientCashEntry::create([...$attributes, 'booking_id' => $booking->id, 'status' => 'due']);
    }

    /** Follow a payment taken on the pay screen. */
    public function refreshCashDue(Booking $booking): void
    {
        if (PatientCashEntry::where('booking_id', $booking->id)->where('status', 'due')->exists()) {
            $this->syncCashDue($booking);
        }
    }

    /** The service is covered now, or the booking left its insurer. */
    public function dropCashDue(Booking $booking): void
    {
        PatientCashEntry::where('booking_id', $booking->id)->where('status', 'due')->delete();
    }
}
