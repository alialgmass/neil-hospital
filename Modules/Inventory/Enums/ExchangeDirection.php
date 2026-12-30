<?php

namespace Modules\Inventory\Enums;

enum ExchangeDirection: string
{
    case Out = 'out';
    case In = 'in';

    public function label(): string
    {
        return match ($this) {
            self::Out => 'بنديهم (خارج)',
            self::In => 'بناخد منهم (داخل)',
        };
    }
}
