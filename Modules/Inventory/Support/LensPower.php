<?php

namespace Modules\Inventory\Support;

/**
 * Formatting helpers for lens dioptre values (power / cylinder).
 */
final class LensPower
{
    /** "+21.50", "-3.00", "0.00". */
    public static function format(float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $value = (float) $value;
        $sign = $value > 0 ? '+' : ($value < 0 ? '-' : '');

        return $sign.number_format(abs($value), 2, '.', '');
    }

    /** Code-safe token for an SKU: +21.5 → "P2150", -3 → "M0300". */
    public static function codeToken(float|string $value): string
    {
        $value = (float) $value;

        return ($value < 0 ? 'M' : 'P').str_pad((string) (int) round(abs($value) * 100), 4, '0', STR_PAD_LEFT);
    }

    /** Item name for a stock line, e.g. "Optima — لينة باور +21.50 سلندر -1.50". */
    public static function lineName(string $productName, float|string|null $power, float|string|null $cylinder = null, ?int $axis = null): string
    {
        $name = $productName;

        if ($power !== null && $power !== '') {
            $name .= ' باور '.self::format($power);
        }

        if ($cylinder !== null && $cylinder !== '' && (float) $cylinder !== 0.0) {
            $name .= ' سلندر '.self::format($cylinder).($axis ? " × {$axis}°" : '');
        }

        return $name;
    }
}
