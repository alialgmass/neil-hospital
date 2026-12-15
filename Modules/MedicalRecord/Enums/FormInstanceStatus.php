<?php

namespace Modules\MedicalRecord\Enums;

/**
 * Status of one filled copy of a catalog form. "Pending" is also used for
 * catalog forms that have no instance yet.
 */
enum FormInstanceStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'لم يبدأ',
            self::InProgress => 'جارٍ الاستكمال',
            self::Completed => 'مكتمل',
            self::Cancelled => 'ملغي',
        };
    }
}
