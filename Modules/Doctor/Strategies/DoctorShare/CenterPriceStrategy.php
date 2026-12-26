<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use App\Enums\Department;
use Modules\Doctor\Services\DoctorShareLookup;

/**
 * Laser/Lasik: the doctor gets whatever is left after the hospital's cut for
 * the service, deducted from the first payment only. A service with no center
 * price configured falls back to the doctor's own fee.
 */
class CenterPriceStrategy implements DoctorShareStrategy
{
    public function __construct(
        private readonly DoctorShareLookup $lookup,
        private readonly DoctorFeeStrategy $doctorFee,
    ) {}

    public function supports(DoctorShareContext $context): bool
    {
        return $context->isDept(Department::Laser, Department::Lasik);
    }

    public function calculate(DoctorShareContext $context): float
    {
        $centerPrice = $this->lookup->centerPrice($context->serviceId, $context->eyeSide);

        if ($centerPrice === null) {
            return $this->doctorFee->calculate($context);
        }

        return $context->isFirstPayment
            ? max(0.0, round($context->netAmount - $centerPrice, 2))
            : max(0.0, $context->netAmount);
    }
}
