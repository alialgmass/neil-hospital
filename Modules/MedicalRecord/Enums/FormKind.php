<?php

namespace Modules\MedicalRecord\Enums;

/**
 * How a catalog entry behaves: a fillable form, the generated index, a static
 * reference page, or the file-custody log.
 */
enum FormKind: string
{
    case Form = 'form';
    case Index = 'index';
    case Reference = 'reference';
    case Tracking = 'tracking';
}
