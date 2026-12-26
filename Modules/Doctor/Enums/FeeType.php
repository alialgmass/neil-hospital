<?php

namespace Modules\Doctor\Enums;

enum FeeType: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::Percentage => 'نسبة مئوية',
            self::Fixed => 'مبلغ ثابت',
        };
    }

    /** A percentage applies to every payment; a fixed fee is earned once, on the first. */
    public function shareOf(float $amount, float $feeValue, bool $isFirstPayment): float
    {
        return match ($this) {
            self::Percentage => round($amount * ($feeValue / 100), 2),
            self::Fixed => $isFirstPayment ? $feeValue : 0.0,
        };
    }
}
