<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use Modules\Doctor\Enums\FeeType;

/**
 * The doctor's per-department fee override (dept_fees). Surgery, lasik, laser
 * and pentacam never reach it: their own strategies are resolved first.
 *
 * A saved override always wins, including a value of 0: a doctor set to 0 in
 * a department earns nothing there, never the global fee.
 */
class DepartmentFeeStrategy implements DoctorShareStrategy
{
    public function supports(DoctorShareContext $context): bool
    {
        return $this->feeEntry($context) !== null;
    }

    public function calculate(DoctorShareContext $context): float
    {
        $entry = $this->feeEntry($context) ?? ['fee_type' => null, 'fee_value' => 0.0];

        return $entry['fee_type']
            ?->shareOf($context->netAmount, $entry['fee_value'], $context->isFirstPayment) ?? 0.0;
    }

    /**
     * The department's override, read from either the current
     * {fee_type, fee_value} shape or the legacy {type, value} one. An entry
     * with an unknown fee type is still an override — it yields nothing.
     *
     * @return array{fee_type: FeeType|null, fee_value: float}|null
     */
    private function feeEntry(DoctorShareContext $context): ?array
    {
        $entry = $context->doctor->dept_fees[$context->dept?->value ?? ''] ?? null;

        if (! is_array($entry)) {
            return null;
        }

        if ($entry === []) {
            return null;
        }

        return [
            'fee_type' => FeeType::tryFrom((string) ($entry['fee_type'] ?? $entry['type'] ?? '')),
            'fee_value' => (float) ($entry['fee_value'] ?? $entry['value'] ?? 0),
        ];
    }
}
