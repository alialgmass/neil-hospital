<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use App\Enums\Department;
use Modules\Booking\Enums\PayMethod;
use Modules\Doctor\Services\DoctorShareLookup;

/**
 * Insurance surgery/lasik: the doctor's own fixed fee for the service, never
 * derived from the service's price/center split. Must be resolved before the
 * surgery and center-price strategies, which would otherwise claim these cases.
 */
class InsuranceFixedFeeStrategy implements DoctorShareStrategy
{
    public function __construct(private readonly DoctorShareLookup $lookup) {}

    public function supports(DoctorShareContext $context): bool
    {
        return $context->payMethod === PayMethod::Insurance
            && $context->isDept(Department::Surgery, Department::Lasik);
    }

    public function calculate(DoctorShareContext $context): float
    {
        return $context->isFirstPayment
            ? $this->lookup->doctorFixedFee($context->doctor, $context->serviceId)
            : 0.0;
    }
}
