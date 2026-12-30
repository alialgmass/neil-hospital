<?php

namespace Modules\MedicalRecord\Enums;

/**
 * Lifecycle of one admission's medical file.
 */
enum EpisodeStatus: string
{
    case Open = 'open';
    case Discharged = 'discharged';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'مفتوح',
            self::Discharged => 'خرج المريض',
            self::Closed => 'مغلق',
            self::Cancelled => 'ملغي',
        };
    }
}
