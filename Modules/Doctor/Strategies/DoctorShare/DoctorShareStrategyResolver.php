<?php

namespace Modules\Doctor\Strategies\DoctorShare;

/**
 * Picks the strategy for a booking. Order is priority: the first strategy
 * that supports the context wins, and DoctorFeeStrategy catches the rest.
 */
class DoctorShareStrategyResolver
{
    /** @var list<DoctorShareStrategy> */
    private readonly array $strategies;

    public function __construct(
        NoShareStrategy $noShare,
        InsuranceFixedFeeStrategy $insuranceFixedFee,
        SurgerySuppliesStrategy $surgerySupplies,
        CenterPriceStrategy $centerPrice,
        DepartmentFeeStrategy $departmentFee,
        private readonly DoctorFeeStrategy $doctorFee,
    ) {
        $this->strategies = [$noShare, $insuranceFixedFee, $surgerySupplies, $centerPrice, $departmentFee];
    }

    public function resolve(DoctorShareContext $context): DoctorShareStrategy
    {
        foreach ($this->strategies as $strategy) {
            if ($strategy->supports($context)) {
                return $strategy;
            }
        }

        return $this->doctorFee;
    }
}
