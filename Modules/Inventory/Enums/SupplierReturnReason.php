<?php

namespace Modules\Inventory\Enums;

enum SupplierReturnReason: string
{
    case Defect = 'defect';
    case NearExpiry = 'near_expiry';
    case Expired = 'expired';
    case WrongPower = 'wrong_power';
    case OverOrder = 'over_order';
    case Replacement = 'replacement';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Defect => 'عيب صناعة',
            self::NearExpiry => 'قرب انتهاء الصلاحية',
            self::Expired => 'منتهي الصلاحية',
            self::WrongPower => 'باور غلط',
            self::OverOrder => 'زيادة عن الطلب',
            self::Replacement => 'استبدال',
            self::Other => 'أخرى',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['value' => $r->value, 'label' => $r->label()], self::cases());
    }
}
