<?php

namespace Modules\Inventory\Enums;

enum StockMovementType: string
{
    case Opening = 'opening';
    case Purchase = 'purchase';
    case ManualAdd = 'manual_add';
    case PurchaseCancel = 'purchase_cancel';
    case Issue = 'issue';
    case DeptReturn = 'dept_return';
    case SupplierReturn = 'supplier_return';
    case ExchangeOut = 'exchange_out';
    case ExchangeIn = 'exchange_in';
    case Surplus = 'surplus';
    case Shortage = 'shortage';
    case Sale = 'sale';

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'رصيد افتتاحي',
            self::Purchase => 'إضافة (شراء)',
            self::ManualAdd => 'إذن إضافة',
            self::PurchaseCancel => 'إلغاء فاتورة',
            self::Issue => 'صرف',
            self::DeptReturn => 'مرتجع من قسم',
            self::SupplierReturn => 'مرتجع لمورد',
            self::ExchangeOut => 'استبدال خارج',
            self::ExchangeIn => 'استبدال داخل',
            self::Surplus => 'زيادة جرد',
            self::Shortage => 'عجز / تالف',
            self::Sale => 'بيع أصناف',
        };
    }

    /** Whether this movement adds to stock (true) or removes from it (false). */
    public function isInbound(): bool
    {
        return match ($this) {
            self::Opening, self::Purchase, self::ManualAdd, self::DeptReturn, self::ExchangeIn, self::Surplus => true,
            default => false,
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
