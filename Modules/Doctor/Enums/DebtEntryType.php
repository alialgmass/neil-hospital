<?php

namespace Modules\Doctor\Enums;

enum DebtEntryType: string
{
    case Incurred = 'incurred';
    case Settled = 'settled';

    /**
     * Part of a booking's own debt absorbed, when it arose, by dues the
     * doctor had already earned and not yet been paid — deducted on the
     * claims statement against that booking.
     */
    case Offset = 'offset';

    public function label(): string
    {
        return match ($this) {
            self::Incurred => 'دين مستحدث',
            self::Settled => 'تسوية دين',
            self::Offset => 'خصم دين من المستحقات',
        };
    }
}
