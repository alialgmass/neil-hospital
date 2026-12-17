<?php

namespace Modules\Doctor\Strategies\DoctorShare;

/** Default: the doctor's own fee_type/fee_value. */
class DoctorFeeStrategy implements DoctorShareStrategy
{
    public function supports(DoctorShareContext $context): bool
    {
        return true;
    }

    public function calculate(DoctorShareContext $context): float
    {
        return $context->doctor->fee_type->shareOf(
            $context->netAmount,
            (float) $context->doctor->fee_value,
            $context->isFirstPayment,
        );
    }
}
