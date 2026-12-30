<?php

namespace Modules\Inventory\Enums;

/** Where the goods of an add permit came from — the credit side of its journal entry. */
enum StockPermitSource: string
{
    case Supplier = 'supplier';
    case OpeningBalance = 'opening_balance';
    case DeptReturn = 'dept_return';

    public function label(): string
    {
        return match ($this) {
            self::Supplier => 'وارد من مورد (على حسابه)',
            self::OpeningBalance => 'رصيد أول المدة',
            self::DeptReturn => 'مرتجع من قسم',
        };
    }

    public function movementType(): StockMovementType
    {
        return match ($this) {
            self::Supplier => StockMovementType::ManualAdd,
            self::OpeningBalance => StockMovementType::Opening,
            self::DeptReturn => StockMovementType::DeptReturn,
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
