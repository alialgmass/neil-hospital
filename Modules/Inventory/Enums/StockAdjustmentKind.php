<?php

namespace Modules\Inventory\Enums;

enum StockAdjustmentKind: string
{
    case DeptReturn = 'dept_return';
    case Surplus = 'surplus';
    case Shortage = 'shortage';

    public function label(): string
    {
        return match ($this) {
            self::DeptReturn => 'مرتجع من قسم (+)',
            self::Surplus => 'زيادة جرد (+)',
            self::Shortage => 'عجز / تالف (−)',
        };
    }

    public function movementType(): StockMovementType
    {
        return match ($this) {
            self::DeptReturn => StockMovementType::DeptReturn,
            self::Surplus => StockMovementType::Surplus,
            self::Shortage => StockMovementType::Shortage,
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $k) => ['value' => $k->value, 'label' => $k->label()], self::cases());
    }
}
