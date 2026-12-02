<?php

namespace Modules\Inventory\Enums;

enum PurchasePayMethod: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case Credit = 'credit';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'نقدي من الخزينة',
            self::Bank => 'تحويل بنكي',
            self::Credit => 'آجل على المورد',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $m) => ['value' => $m->value, 'label' => $m->label()], self::cases());
    }
}
