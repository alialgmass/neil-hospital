<?php

namespace Modules\Accounting\Services;

use BackedEnum;
use Illuminate\Support\Str;

/**
 * Builds the detailed Arabic "البيان" (narration) for journal and treasury
 * entries in one consistent shape:
 *
 *   {العملية} — {التسمية}: {القيمة} — {التسمية}: {القيمة} …
 *
 * Empty details are skipped so callers can pass optional values freely.
 */
final class JournalNarration
{
    /** The size of the description columns (journal_entries, treasury_entries). */
    public const MAX_LENGTH = 300;

    /**
     * @param  array<string, string|int|float|BackedEnum|null>  $details  label => value
     */
    public static function make(string $title, array $details = []): string
    {
        $parts = [$title];

        foreach ($details as $label => $value) {
            $text = self::stringify($value);

            if ($text !== '') {
                $parts[] = "{$label}: {$text}";
            }
        }

        return self::fit(implode(' — ', $parts));
    }

    /** Shorten a بيان to what the column holds, the ellipsis included. */
    public static function fit(string $narration): string
    {
        return mb_strlen($narration) <= self::MAX_LENGTH
            ? $narration
            : rtrim(mb_substr($narration, 0, self::MAX_LENGTH - 1)).'…';
    }

    /** Add a note at the end of a بيان, shortening the بيان rather than the note. */
    public static function append(string $narration, string $note): string
    {
        $suffix = " — {$note}";

        return Str::limit($narration, self::MAX_LENGTH - mb_strlen($suffix) - 1, '…').$suffix;
    }

    public static function money(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 2, '.', ',').' ج';
    }

    private static function stringify(string|int|float|BackedEnum|null $value): string
    {
        if ($value instanceof BackedEnum) {
            return method_exists($value, 'label') ? (string) $value->label() : (string) $value->value;
        }

        return trim((string) $value);
    }
}
