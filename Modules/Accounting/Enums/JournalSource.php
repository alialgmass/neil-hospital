<?php

namespace Modules\Accounting\Enums;

enum JournalSource: string
{
    case MANUAL = 'manual';
    case BOOKING = 'booking';
    case AUTO_BOOKING = 'auto_booking';
    case PURCHASE = 'purchase';
    case EXPENSE = 'expense';
    case SALARY = 'salary';
    case SETTLEMENT = 'settlement';
    case INSURANCE_CLAIM = 'insurance_claim';
    case INSURANCE_COLLECT = 'insurance_collect';
    case INSURANCE_DEPOSIT = 'insurance_deposit';
    case SUPPLIES_USED = 'supplies_used';
    case ITEM_SALE = 'item_sale';
    case DOCTOR_SHIFT = 'doctor_shift';
    case DOCTOR_PAYMENT = 'doctor_payment';
    case INSURANCE_DOCTOR_PAYMENT = 'insurance_doctor_payment';
    case SUPPLIER_PAYMENT = 'supplier_payment';
    case REVERSAL = 'reversal';
    case OPENING_BALANCE = 'opening_balance';
    case PURCHASE_RETURN = 'purchase_return';
    case LENS_EXCHANGE = 'lens_exchange';
    case STOCK_ADJUSTMENT = 'stock_adjustment';
    case TREASURY_MANUAL = 'treasury_manual';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'يدوي',
            self::BOOKING => 'حجز',
            self::AUTO_BOOKING => 'حجز تلقائي',
            self::PURCHASE => 'مشتريات',
            self::EXPENSE => 'مصروفات',
            self::SALARY => 'رواتب',
            self::SETTLEMENT => 'تسوية',
            self::INSURANCE_CLAIM => 'مطالبة تأمين',
            self::INSURANCE_COLLECT => 'تحصيل تأمين',
            self::INSURANCE_DEPOSIT => 'أمانة مريض تعاقد',
            self::SUPPLIES_USED => 'صرف مستلزمات',
            self::ITEM_SALE => 'بيع أصناف',
            self::DOCTOR_SHIFT => 'شيفت طبيب',
            self::DOCTOR_PAYMENT => 'صرف مستحقات طبيب',
            self::INSURANCE_DOCTOR_PAYMENT => 'استحقاق أتعاب طبيب تأمين',
            self::SUPPLIER_PAYMENT => 'سداد مورد',
            self::REVERSAL => 'عكس قيد (إلغاء)',
            self::OPENING_BALANCE => 'قيد افتتاحي',
            self::PURCHASE_RETURN => 'مرتجع مشتريات',
            self::LENS_EXCHANGE => 'استبدال عدسات',
            self::STOCK_ADJUSTMENT => 'تسوية مخزن',
            self::TREASURY_MANUAL => 'حركة خزينة / إيصال',
        };
    }
}
