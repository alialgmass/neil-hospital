<?php

namespace Modules\MedicalRecord\Enums;

/**
 * What a signature row records.
 */
enum SignatureAction: string
{
    case Sign = 'sign';
    case Amend = 'amend';
    case Override = 'override';
    case Cancel = 'cancel';

    public function label(): string
    {
        return match ($this) {
            self::Sign => 'توقيع',
            self::Amend => 'تصحيح',
            self::Override => 'تجاوز تسلسل سير العمل',
            self::Cancel => 'إلغاء',
        };
    }
}
