<?php

namespace Modules\Doctor\Services;

use App\Enums\EyeSide;
use Illuminate\Support\Facades\DB;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;

/**
 * The stored figures a doctor's share is built from, shared by the share
 * strategies and DoctorClaimsService.
 */
class DoctorShareLookup
{
    /**
     * Supplies actually consumed on this case. Both individually-picked items
     * and بنود (SupplyBundle) are merged into supply_total by
     * SurgeryService::recordSupplies(), so this single figure covers both.
     */
    public function supplyTotal(string $bookingId): float
    {
        return (float) (DB::table('surgeries')
            ->where('booking_id', $bookingId)
            ->value('supply_total') ?? 0.0);
    }

    /** The development-fund fee configured on the service. */
    public function devFee(?string $serviceId): float
    {
        if ($serviceId === null) {
            return 0.0;
        }

        return (float) (Service::whereKey($serviceId)->value('dev_treasury_fee') ?? 0);
    }

    /**
     * The hospital's cut of a Laser/Lasik service — deducted from the
     * paid amount, the doctor keeps the remainder. Two
     * configurations, checked in order:
     *
     * 1. Eye-priced service, booking has a recorded eye side: the cut is the
     *    service's price for that side (one_eye_price / both_eyes_price) —
     *    the patient is expected to pay above this floor; the doctor's share
     *    is whatever they paid beyond it (0 if they paid exactly the floor).
     *    Gated on the booking actually carrying an eye side so this never
     *    fires for bookings that predate eye tracking — a migration
     *    backfilled one_eye_price = price on every existing service, so
     *    without this gate every legacy fixed-center booking would wrongly
     *    match here too and its doctor share would silently zero out.
     * 2. Legacy fixed-center service (center_type = 'fixed'): the cut is the
     *    flat center_val, regardless of eye side.
     *
     * Returns null when neither applies, so callers fall back to the
     * doctor's own fee_type/fee_value.
     */
    public function centerPrice(?string $serviceId, EyeSide|string|null $eyeSide = null): ?float
    {
        if ($serviceId === null) {
            return null;
        }

        $service = DB::table('services')->where('id', $serviceId)
            ->first(['center_type', 'center_val', 'one_eye_price', 'both_eyes_price']);

        if (! $service) {
            return null;
        }

        if ($eyeSide !== null) {
            $eyeSideValue = $eyeSide instanceof EyeSide ? $eyeSide->value : $eyeSide;
            $eyePrice = $eyeSideValue === EyeSide::OU->value ? $service->both_eyes_price : $service->one_eye_price;

            if ($eyePrice !== null) {
                return (float) $eyePrice;
            }
        }

        if ($service->center_type !== 'fixed') {
            return null;
        }

        return (float) $service->center_val;
    }

    /**
     * The doctor's fixed fee for a service: their own per-service rate
     * (doctor_service.fee), falling back to the service's default_dr_fee.
     * Never derived from the service's price/center split — the same rule as
     * SyncDoctorEntitlementAction::resolveFee().
     */
    public function doctorFixedFee(Doctor $doctor, ?string $serviceId): float
    {
        if ($serviceId === null) {
            return 0.0;
        }

        $pivotFee = $doctor->feeForService($serviceId);

        if ($pivotFee !== null) {
            return $pivotFee;
        }

        return (float) (Service::whereKey($serviceId)->value('default_dr_fee') ?? 0);
    }
}
