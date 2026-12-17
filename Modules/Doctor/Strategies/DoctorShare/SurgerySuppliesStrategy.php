<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use App\Enums\Department;
use Modules\Doctor\Services\DoctorShareLookup;

/**
 * Surgery: the doctor gets the paid amount minus the supplies cost. Supplies
 * come off the first payment only; later installments go to the doctor in full.
 */
class SurgerySuppliesStrategy implements DoctorShareStrategy
{
    public function __construct(private readonly DoctorShareLookup $lookup) {}

    public function supports(DoctorShareContext $context): bool
    {
        return $context->isDept(Department::Surgery);
    }

    public function calculate(DoctorShareContext $context): float
    {
        $supplies = $context->isFirstPayment ? $this->lookup->supplyTotal($context->bookingId) : 0.0;

        return max(0.0, $context->netAmount - $supplies);
    }
}
