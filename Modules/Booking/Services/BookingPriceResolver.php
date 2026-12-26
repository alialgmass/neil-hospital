<?php

namespace Modules\Booking\Services;

use App\Enums\Department;
use App\Enums\EyeSide;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Insurance\Models\PriceList;

/**
 * The single place a booking's price is decided — shared by the create and
 * update requests so the booking form, the stored price and the insurance
 * claim never disagree.
 *
 * - Each service is priced from the catalog (`ServicePricingService`): the
 *   cash eye price, the insurance eye price, or — for an insurance company
 *   with an active price list that lists the service — the list's price as it
 *   stands, for one eye or both (an insurance price is never doubled).
 * - A price typed by a user with `booking.edit_prices` is kept as typed.
 * - Editing a booking without touching what drives its price (service, eye,
 *   payer, company) keeps its stored price: an edit to the phone number never
 *   re-prices a booking against today's catalog.
 */
class BookingPriceResolver
{
    public function __construct(private readonly ServicePricingService $pricing) {}

    /**
     * @param  array<string, mixed>  $input  The submitted booking fields.
     * @return array{price: float|null, services: array<int, array{service_id: string, service_name: string, price: float}>}
     *                                                                                                                       `price` is null when there is nothing to price from and nothing to keep.
     */
    public function resolve(array $input, bool $canEditPrices, ?Booking $current = null): array
    {
        $typedPrice = $canEditPrices && is_numeric($input['price'] ?? null) ? (float) $input['price'] : null;
        $keepsStoredPrice = $current !== null && $this->pricingInputsUnchanged($input, $current);
        $lines = $this->isLabs($input) ? $this->labsLines($input) : [];

        $catalogPrice = $this->isLabs($input)
            ? array_sum(array_column($lines, 'price'))
            : $this->singleServicePrice($input);

        $price = $typedPrice
            ?? ($keepsStoredPrice ? (float) $current->price : null)
            ?? $catalogPrice
            ?? ($current !== null ? (float) $current->price : null);

        return ['price' => $price, 'services' => $lines];
    }

    /**
     * The catalog price of one service for a payer: the insurer's price list
     * first, then the service's own insurance / cash eye price. Null when
     * there is no service or it has no price.
     */
    public function catalogPriceFor(?string $serviceId, ?string $eyeSide, ?string $payMethod, ?string $insCompanyId): ?float
    {
        return $this->singleServicePrice([
            'service_id' => $serviceId,
            'eye_side' => $eyeSide,
            'pay_method' => $payMethod,
            'ins_company_id' => $insCompanyId,
        ]);
    }

    /**
     * The active price list the booking form applies for an insurance company:
     * the first by name, exactly as the form's `activePriceList` picks it.
     */
    public function activePriceListFor(?string $insCompanyId): ?PriceList
    {
        if (blank($insCompanyId)) {
            return null;
        }

        return PriceList::query()
            ->where('ins_company_id', $insCompanyId)
            ->where('is_active', true)
            ->with('items:price_list_id,service_id,price')
            ->orderBy('name')
            ->first();
    }

    /**
     * Whether the payer is one that never carries an insurance company or an
     * insurer's share (cash, card, transfer).
     */
    public function isSelfPay(?string $payMethod): bool
    {
        return in_array($payMethod, [PayMethod::Cash->value, PayMethod::Card->value, PayMethod::Transfer->value], true);
    }

    /** @param  array<string, mixed>  $input */
    private function isLabs(array $input): bool
    {
        return ($input['dept'] ?? null) === Department::Labs->value
            && count($this->labsServiceIds($input)) > 0;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    private function labsServiceIds(array $input): array
    {
        return array_values(array_filter((array) ($input['service_ids'] ?? [])));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array{service_id: string, service_name: string, price: float}>
     */
    private function labsLines(array $input): array
    {
        $serviceIds = $this->labsServiceIds($input);
        $services = Service::whereIn('id', $serviceIds)->get()->keyBy('id');
        $priceList = $this->priceListForInput($input);
        $eye = $this->eyeSide($input);

        return collect($serviceIds)
            ->map(function (string $serviceId) use ($services, $priceList, $eye, $input): ?array {
                $service = $services->get($serviceId);

                if (! $service) {
                    return null;
                }

                return [
                    'service_id' => $service->id,
                    'service_name' => $service->name,
                    'price' => $this->servicePrice($service, $eye, $this->isInsurance($input), $priceList) ?? 0.0,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** @param  array<string, mixed>  $input */
    private function singleServicePrice(array $input): ?float
    {
        $serviceId = $input['service_id'] ?? null;
        $service = is_string($serviceId) && $serviceId !== '' ? Service::find($serviceId) : null;

        if (! $service) {
            return null;
        }

        return $this->servicePrice($service, $this->eyeSide($input), $this->isInsurance($input), $this->priceListForInput($input));
    }

    private function servicePrice(Service $service, ?EyeSide $eye, bool $isInsurance, ?PriceList $priceList): ?float
    {
        $listPrice = $priceList?->items->firstWhere('service_id', $service->id)?->price;

        if ($listPrice !== null) {
            return round((float) $listPrice, 2);
        }

        return $isInsurance
            ? $this->pricing->resolveInsuranceEyePrice($service, $eye)
            : $this->pricing->resolveEyePrice($service, $eye);
    }

    /** @param  array<string, mixed>  $input */
    private function priceListForInput(array $input): ?PriceList
    {
        return $this->isInsurance($input) ? $this->activePriceListFor($input['ins_company_id'] ?? null) : null;
    }

    /** @param  array<string, mixed>  $input */
    private function isInsurance(array $input): bool
    {
        return ($input['pay_method'] ?? null) === PayMethod::Insurance->value;
    }

    /** @param  array<string, mixed>  $input */
    private function eyeSide(array $input): ?EyeSide
    {
        $eye = $input['eye_side'] ?? null;

        return is_string($eye) ? EyeSide::tryFrom($eye) : null;
    }

    /**
     * The fields that decide a booking's price are the same as stored.
     *
     * @param  array<string, mixed>  $input
     */
    private function pricingInputsUnchanged(array $input, Booking $current): bool
    {
        $same = fn (mixed $submitted, mixed $stored): bool => (string) ($submitted ?? '') === (string) ($stored ?? '');

        if (! $same($input['dept'] ?? null, $current->dept?->value)
            || ! $same($input['eye_side'] ?? null, $current->eye_side?->value)
            || ! $same($input['pay_method'] ?? null, $current->pay_method?->value)
            || ! $same($input['ins_company_id'] ?? null, $current->ins_company_id)) {
            return false;
        }

        if ($this->isLabs($input)) {
            $submitted = $this->labsServiceIds($input);
            $stored = $current->services()->pluck('service_id')->all();
            sort($submitted);
            sort($stored);

            return $submitted === $stored;
        }

        return $same($input['service_id'] ?? null, $current->service_id);
    }
}
