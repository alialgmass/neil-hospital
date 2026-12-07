<?php

namespace Modules\Doctor\Strategies\DoctorShare;

/**
 * One way of working out the primary doctor's gross share of a booking,
 * before delegated/anesthesia fees are taken off it.
 */
interface DoctorShareStrategy
{
    public function supports(DoctorShareContext $context): bool;

    public function calculate(DoctorShareContext $context): float;
}
