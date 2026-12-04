<?php

namespace App\Finance;

use InvalidArgumentException;

/**
 * Amounts are integer cents everywhere (AD-002). This class is the only bridge with text:
 * it converts with string and integer operations only, never through a floating-point number.
 */
final class Money
{
    private const NARROW_NO_BREAK_SPACE = "\u{202F}";

    private const NO_BREAK_SPACE = "\u{00A0}";

    /**
     * "1 234,56" → 123456. Accepts an optional sign, digits (grouped by spaces or not), and at most
     * two decimals after a comma or a dot. Anything else is refused: an amount is never rounded or
     * guessed silently.
     */
    public static function parse(string $text): int
    {
        $normalized = str_replace([self::NARROW_NO_BREAK_SPACE, self::NO_BREAK_SPACE, '−'], [' ', ' ', '-'], trim($text));

        if (preg_match('/^([+-]?)(\d{1,3}(?: \d{3})+|\d{1,15})(?:[.,](\d{1,2}))?$/', $normalized, $parts) !== 1) {
            throw new InvalidArgumentException("Montant invalide : « {$text} ».");
        }

        $units = str_replace(' ', '', $parts[2]);
        if (strlen($units) > 15) {
            throw new InvalidArgumentException("Montant trop grand : « {$text} ».");
        }
        $cents = (int) $units * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$cents : $cents;
    }

    /**
     * 123456 → "1 234,56 €" (French grouping, non-breaking spaces).
     */
    public static function format(int $cents): string
    {
        $digits = str_pad(ltrim((string) $cents, '-'), 3, '0', STR_PAD_LEFT);
        $units = substr($digits, 0, -2);
        // Grouped with a plain space first: strrev() works on bytes and would break a multi-byte separator.
        $grouped = str_replace(' ', self::NARROW_NO_BREAK_SPACE, strrev(implode(' ', str_split(strrev($units), 3))));

        return ($cents < 0 ? '-' : '').$grouped.','.substr($digits, -2).self::NO_BREAK_SPACE.'€';
    }

    /**
     * -123456 → "-1234,56": the sign, the digits, a comma and two decimals — no grouping, no symbol.
     * What a file read by a spreadsheet holds (docs/EXPORTS.md).
     */
    public static function ungrouped(int $cents): string
    {
        $digits = str_pad(ltrim((string) $cents, '-'), 3, '0', STR_PAD_LEFT);

        return ($cents < 0 ? '-' : '').substr($digits, 0, -2).','.substr($digits, -2);
    }
}
