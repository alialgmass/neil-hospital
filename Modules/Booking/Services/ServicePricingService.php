<?php

namespace Modules\Booking\Services;

use App\Enums\EyeSide;
use Modules\Booking\Models\Service;

/**
 * Resolves the price for a service based on the selected eye side.
 *
 * The booking price is ALWAYS derived server-side from the service's
 * one-eye / both-eyes prices (the insurance ones for insurance bookings) — the client-submitted price is never trusted
 * whenever a service is selected. A client price is only honoured as a
 * fallback for service-less bookings (e.g. manual walk-in charges).
 */
class ServicePricingService
{
    /**
     * The price for the given service + eye side, or null when the service
     * has no price configured at all (neither eye price nor legacy price).
     *
     * A configured price of 0 is a real price and is returned as 0.0 — it is
     * never treated as "unconfigured".
     */
    public function resolveEyePrice(Service $service, ?EyeSide $eyeSide): ?float
    {
        $legacy = $service->price !== null ? (float) $service->price : null;
        $oneEye = $service->one_eye_price !== null ? (float) $service->one_eye_price : $legacy;

        if ($eyeSide === EyeSide::OU) {
            $bothEyes = $service->both_eyes_price !== null
                ? (float) $service->both_eyes_price
                : ($oneEye !== null ? $oneEye * 2 : null);

            return $bothEyes;
        }

        return $oneEye;
    }

    /**
     * The insurance price for the given service + eye side.
     *
     * One eye: the insurance one-eye price, then the general `ins_price`,
     * then the cash eye price. Both eyes: see insuranceBothEyesPrice().
     */
    public function resolveInsuranceEyePrice(Service $service, ?EyeSide $eyeSide): ?float
    {
        if ($eyeSide === EyeSide::OU) {
            return $this->insuranceBothEyesPrice($service);
        }

        $legacy = (float) $service->ins_price > 0 ? (float) $service->ins_price : null;
        $oneEye = $service->ins_one_eye_price !== null ? (float) $service->ins_one_eye_price : $legacy;

        return $oneEye ?? $this->resolveEyePrice($service, $eyeSide);
    }

    /**
     * The insurer pays the agreed price as it stands: without a both-eyes
     * price the one-eye price covers both eyes, it is never doubled. Takes
     * the first price set (a 0 counts as not set).
     */
    private function insuranceBothEyesPrice(Service $service): ?float
    {
        $candidates = [
            $service->ins_both_eyes_price,
            $service->ins_one_eye_price,
            $service->ins_price,
            $service->both_eyes_price,
            $service->one_eye_price,
            $service->price,
        ];

        foreach ($candidates as $price) {
            if ((float) $price > 0) {
                return (float) $price;
            }
        }

        // Nothing above 0: 0.0 for a service priced at 0, null for one with no price.
        return $this->resolveEyePrice($service, EyeSide::OU);
    }

    /**
     * Resolve the cash or insurance eye price depending on the payer.
     */
    private function resolveFor(Service $service, ?EyeSide $eyeSide, bool $isInsurance): ?float
    {
        return $isInsurance
            ? $this->resolveInsuranceEyePrice($service, $eyeSide)
            : $this->resolveEyePrice($service, $eyeSide);
    }

    /**
     * Resolve the server-side price for a booking request.
     *
     * When a valid service is selected the returned price is derived purely
     * from that service and the eye side; the client `$fallback` is ignored.
     * The `$fallback` is only returned when no service is selected, the
     * service does not exist, or the service has no price configured.
     */
    public function priceFor(?string $serviceId, ?string $eyeSide, ?float $fallback = null, bool $isInsurance = false): ?float
    {
        if (! $serviceId) {
            return $fallback;
        }

        $service = Service::find($serviceId);

        if (! $service) {
            return $fallback;
        }

        $eye = $eyeSide ? EyeSide::tryFrom($eyeSide) : null;

        return $this->resolveFor($service, $eye, $isInsurance) ?? $fallback;
    }

    /**
     * Sum the prices of several services (used by multi-service bookings,
     * e.g. the Labs department). Services with no configured price and no
     * fallback contribute 0 to the total.
     *
     * @param  array<int, string>  $serviceIds
     * @return array<int, array{service_id: string, service_name: string, price: float}>
     */
    public function priceForMany(array $serviceIds, ?string $eyeSide, bool $isInsurance = false): array
    {
        $services = Service::whereIn('id', $serviceIds)->get()->keyBy('id');
        $eye = $eyeSide ? EyeSide::tryFrom($eyeSide) : null;

        return collect($serviceIds)
            ->map(function (string $serviceId) use ($services, $eye, $isInsurance) {
                $service = $services->get($serviceId);

                if (! $service) {
                    return null;
                }

                return [
                    'service_id' => $service->id,
                    'service_name' => $service->name,
                    'price' => $this->resolveFor($service, $eye, $isInsurance) ?? 0.0,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
