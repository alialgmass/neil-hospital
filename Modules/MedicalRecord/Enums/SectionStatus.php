<?php

namespace Modules\MedicalRecord\Enums;

/**
 * A section is a draft until its owner signs it; later corrections mark it amended.
 */
enum SectionStatus: string
{
    case Draft = 'draft';
    case Signed = 'signed';
    case Amended = 'amended';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'مسودة',
            self::Signed => 'موقّع',
            self::Amended => 'موقّع (مُصحَّح)',
        };
    }
}
