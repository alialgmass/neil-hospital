<?php

namespace App\Enums;

enum DemoRequestIntent: string
{
    case Demo = 'demo';
    case Sales = 'sales';

    public function label(): string
    {
        return match ($this) {
            self::Demo => 'طلب عرض',
            self::Sales => 'تواصل مع المبيعات',
        };
    }
}
