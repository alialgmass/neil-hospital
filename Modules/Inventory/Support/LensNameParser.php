<?php

namespace Modules\Inventory\Support;

/**
 * Reads the lens type and power out of a legacy free-text item name such as
 * «عدسة صلبة باور 12» or «عدسه لينه -3», for back-filling the catalog.
 */
final class LensNameParser
{
    /**
     * Normalized type keyword → lens type name as seeded in `lens_types`.
     *
     * @var array<string, string>
     */
    private const TYPES = [
        'ايرس كلو' => 'أيرس كلو',
        'ارتيزان' => 'أرتيزان',
        'امريكي' => 'أمريكي',
        'صلبه' => 'صلبة',
        'لينه' => 'لينة',
        'لاصقه' => 'لاصقة',
    ];

    /** Brand names that mark a lens as American (أمريكي). */
    private const AMERICAN_BRANDS = ['انفستا', 'ايكون'];

    /**
     * @return array{type: string, power: float}|null
     */
    public static function parse(string $name): ?array
    {
        $normalized = self::normalize($name);

        if (! str_starts_with($normalized, 'عدسه') || ! preg_match('/(-?\+?\d+(?:\.\d+)?)\s*$/u', $normalized, $power)) {
            return null;
        }

        $powerValue = (float) str_replace('+', '', $power[1]);

        foreach (self::TYPES as $keyword => $type) {
            if (str_contains($normalized, $keyword)) {
                return ['type' => $type, 'power' => $powerValue];
            }
        }

        foreach (self::AMERICAN_BRANDS as $brand) {
            if (str_contains($normalized, $brand)) {
                return ['type' => 'أمريكي', 'power' => $powerValue];
            }
        }

        return null;
    }

    /** Name with its trailing power (and a "باور" label before it) removed. */
    public static function baseName(string $name): string
    {
        $base = preg_replace('/\s*(باور)?\s*[-+]?\d+(?:\.\d+)?\s*$/u', '', trim($name));

        return trim((string) $base) ?: trim($name);
    }

    public static function normalize(string $value): string
    {
        $value = strtr(trim($value), [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        ]);

        return (string) preg_replace('/\s+/u', ' ', $value);
    }
}
