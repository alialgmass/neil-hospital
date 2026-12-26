<?php

namespace Modules\Doctor\Services;

use App\Enums\EyeSide;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Models\Setting;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;

/**
 * The stored figures a doctor's share is built from, shared by the share
 * strategies and DoctorClaimsService.
 */
class DoctorShareLookup
{
    /** Settings key of the center's default doctor fee for insurance cases. */
    public const INSURANCE_DEFAULT_FEE_SETTING = 'insurance_default_doctor_fee';

    /**
     * Rows preloaded by batch() for the duration of one claims calculation —
     * null outside a batch, so every lookup then reads live from the database.
     *
     * @var array{supplies: array<string, float>, bookingIds: array<string, int>, services: Collection<string, object>, doctorIds: array<string, int>, doctorFees: array<string, array<string, float>>}|null
     */
    private ?array $batch = null;

    /**
     * Run $callback with the supplies, services and per-doctor service fees of
     * the given bookings loaded in a handful of queries instead of several per
     * booking. Lookups for anything not preloaded still fall through to the
     * database, so results are identical with or without the batch.
     *
     * @template TResult
     *
     * @param  iterable<int, object>  $bookings  bookings table rows or models (id, service_id)
     * @param  iterable<int, string>  $doctorIds
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function batch(iterable $bookings, iterable $doctorIds, Closure $callback): mixed
    {
        if ($this->batch !== null) {
            return $callback();
        }

        $bookings = collect($bookings);
        $bookingIds = $bookings->pluck('id')->filter()->unique()->values();
        $serviceIds = $bookings->pluck('service_id')->filter()->unique()->values();
        $doctorIds = collect($doctorIds)->filter()->unique()->values();

        $supplies = [];
        foreach ($bookingIds->chunk(500) as $chunk) {
            DB::table('surgeries')
                ->whereIn('booking_id', $chunk->all())
                ->get(['booking_id', 'supply_total'])
                ->each(function (object $row) use (&$supplies): void {
                    $supplies[$row->booking_id] ??= (float) ($row->supply_total ?? 0.0);
                });
        }

        $services = collect();
        foreach ($serviceIds->chunk(500) as $chunk) {
            $services = $services->merge(DB::table('services')
                ->whereIn('id', $chunk->all())
                ->get(['id', 'dev_treasury_fee', 'default_dr_fee', 'center_type', 'center_val', 'one_eye_price', 'both_eyes_price'])
                ->keyBy('id'));
        }

        $doctorFees = [];
        if ($doctorIds->isNotEmpty() && $serviceIds->isNotEmpty()) {
            DB::table('doctor_service')
                ->whereIn('doctor_id', $doctorIds->all())
                ->whereIn('service_id', $serviceIds->all())
                ->get(['doctor_id', 'service_id', 'fee'])
                ->each(function (object $row) use (&$doctorFees): void {
                    $doctorFees[$row->doctor_id][$row->service_id] ??= (float) $row->fee;
                });
        }

        $this->batch = [
            'supplies' => $supplies,
            'bookingIds' => $bookingIds->flip()->all(),
            'services' => $services,
            'doctorIds' => $doctorIds->flip()->all(),
            'doctorFees' => $doctorFees,
        ];

        try {
            return $callback();
        } finally {
            $this->batch = null;
        }
    }

    /**
     * Supplies actually consumed on this case. Both individually-picked items
     * and بنود (SupplyBundle) are merged into supply_total by
     * SurgeryService::recordSupplies(), so this single figure covers both.
     */
    public function supplyTotal(string $bookingId): float
    {
        if ($this->batch !== null && isset($this->batch['bookingIds'][$bookingId])) {
            return $this->batch['supplies'][$bookingId] ?? 0.0;
        }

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

        if ($service = $this->batchedService($serviceId)) {
            return (float) ($service->dev_treasury_fee ?? 0);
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

        $service = $this->batchedService($serviceId) ?? DB::table('services')->where('id', $serviceId)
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

        $service = $this->batchedService($serviceId);

        $pivotFee = $service !== null && isset($this->batch['doctorIds'][$doctor->id])
            ? ($this->batch['doctorFees'][$doctor->id][$serviceId] ?? null)
            : $doctor->feeForService($serviceId);

        if ($pivotFee !== null) {
            return $pivotFee;
        }

        if ($service !== null) {
            return (float) ($service->default_dr_fee ?? 0);
        }

        return (float) (Service::whereKey($serviceId)->value('default_dr_fee') ?? 0);
    }

    /**
     * The doctor's fee on an insurance case: their fixed fee for the
     * service, or — when neither the doctor nor the service sets one — the
     * center's default insurance fee (settings), so a case never silently
     * earns the doctor nothing.
     */
    public function insuranceFee(Doctor $doctor, ?string $serviceId): float
    {
        $fee = $this->doctorFixedFee($doctor, $serviceId);

        return $fee > 0 ? $fee : (self::insuranceDefaultFee() ?? 0.0);
    }

    /** The center's default doctor fee for insurance cases, or null when unset. */
    public static function insuranceDefaultFee(): ?float
    {
        $fee = (float) Setting::getValue(self::INSURANCE_DEFAULT_FEE_SETTING, 0);

        return $fee > 0 ? $fee : null;
    }

    /** The service row preloaded by batch(), when one is running and covers it. */
    private function batchedService(string $serviceId): ?object
    {
        return $this->batch['services'][$serviceId] ?? null;
    }
}
