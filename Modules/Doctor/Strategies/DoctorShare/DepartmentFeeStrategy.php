<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use Modules\Doctor\Enums\FeeType;

/**
 * The doctor's per-department fee override (dept_fees). Surgery, lasik, laser
 * and pentacam never reach it: their own strategies are resolved first.
 */
class DepartmentFeeStrategy implements DoctorShareStrategy
{
    public function supports(DoctorShareContext $context): bool
    {
        return ! empty($this->feeEntry($context));
    }

    public function calculate(DoctorShareContext $context): float
    {
        $entry = $this->feeEntry($context) ?? [];

        return FeeType::tryFrom($entry['fee_type'] ?? '')
            ?->shareOf($context->netAmount, (float) ($entry['fee_value'] ?? 0), $context->isFirstPayment) ?? 0.0;
    }

    /**
     * @return array{fee_type?: string, fee_value?: float|int|string}|null
     */
    private function feeEntry(DoctorShareContext $context): ?array
    {
        return $context->doctor->dept_fees[$context->dept?->value ?? ''] ?? null;
    }
}
