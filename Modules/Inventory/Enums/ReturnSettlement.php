<?php

namespace Modules\Inventory\Enums;

enum ReturnSettlement: string
{
    case Payable = 'payable';
    case Cash = 'cash';
    case Bank = 'bank';

    public function label(): string
    {
        return match ($this) {
            self::Payable => 'تتخصم من حساب المورد',
            self::Cash => 'المورد رجّعها كاش',
            self::Bank => 'رجّعها تحويل',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
