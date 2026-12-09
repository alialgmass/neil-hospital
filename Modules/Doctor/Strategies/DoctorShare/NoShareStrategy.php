<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use App\Enums\Department;

/** Pentacam never generates a doctor fee, regardless of fee configuration. */
class NoShareStrategy implements DoctorShareStrategy
{
    public function supports(DoctorShareContext $context): bool
    {
        return $context->isDept(Department::Pentacam);
    }

    public function calculate(DoctorShareContext $context): float
    {
        return 0.0;
    }
}
