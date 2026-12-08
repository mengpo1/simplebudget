<?php

namespace App\Imports;

use Illuminate\Support\Str;

/**
 * Suggests how to read a CSV file. Only an aid for the settings screen: every value is a proposal
 * the user confirms before anything is read with it, and a value that cannot be deduced without
 * ambiguity is left out rather than guessed.
 */
final class CsvSniffer
{
    private const ROWS = 50;

    private const MAX_SKIPPED_LINES = 10;

    /** Usual French and English header names of each role, lower case and without accents. */
    private const HEADERS = [
        'date' => '/^date(?!.*(valeur|value))/',
        'label' => '/^(libelle|label|description|intitule|designation)/',
        'amount' => '/^(montant|amount)/',
        'debit' => '/^debit/',
        'credit' => '/^credit/',
        'reference' => '/^ref(erence)?\b/',
    ];

    /**
     * @return array<string, mixed> some keys of CsvProfile::toArray(); always encoding and skip_lines
     */
    public static function suggest(string $content): array
    {
        $encoding = match (true) {
            str_starts_with($content, "\xFF\xFE"), str_starts_with($content, "\xFE\xFF") => 'UTF-16',
            mb_check_encoding($content, 'UTF-8') => 'UTF-8',
            default => 'Windows-1252',
        };
        $suggested = ['encoding' => $encoding, 'skip_lines' => 0];

        $layout = self::layout($content, $encoding);
        if ($layout === null) {
            return $suggested;
        }
        [$delimiter, $skipLines, $rows] = $layout;
        $suggested = ['delimiter' => $delimiter, 'skip_lines' => $skipLines] + $suggested;

        // A line with a cell made of digits only (a date, an amount) is data; a header has none.
        $isData = fn (array $cells): bool => preg_grep('/^[+-]?[0-9][0-9 .,\/-]*$/', array_map('trim', $cells)) !== [];
        if ($isData($rows[0])) {
            return ['has_header' => false] + $suggested;
        }
        if (! collect($rows)->skip(1)->every($isData)) {
            return $suggested;
        }
        $suggested['has_header'] = true;

        try {
            $table = CsvReader::sample($content, $delimiter, $encoding, true, $skipLines, self::ROWS);
        } catch (UnreadableStatement) {
            return $suggested;
        }

        // A role is suggested only when exactly one column bears one of its names.
        $found = [];
        foreach (self::HEADERS as $role => $pattern) {
            $matching = array_filter($table['columns'], fn (string $column): bool => preg_match($pattern, Str::lower(Str::ascii($column))) === 1);
            if (count($matching) === 1) {
                $found[$role] = (string) reset($matching);
            }
        }
        $values = fn (string $role): array => isset($found[$role])
            ? array_values(array_filter(array_map('trim', array_column($table['rows'], (int) array_search($found[$role], $table['columns'], true))), fn (string $value): bool => $value !== ''))
            : [];

        if (isset($found['date'])) {
            $suggested['date_column'] = $found['date'];
            $dates = collect($values('date'));
            $formats = array_filter(CsvProfile::DATE_FORMATS, fn (string $format): bool => $dates->isNotEmpty() && $dates->every(fn (string $date): bool => CsvReader::date($date, $format) !== null));
            if (count($formats) === 1) {
                $suggested['date_format'] = reset($formats);
            }
        }
        if (isset($found['label'])) {
            $suggested['label_columns'] = [$found['label']];
        }
        if (isset($found['reference'])) {
            $suggested['reference_column'] = $found['reference'];
        }

        $amounts = [];
        if (isset($found['amount']) && ! isset($found['debit']) && ! isset($found['credit'])) {
            $suggested['amount_column'] = $found['amount'];
            $amounts = $values('amount');
        } elseif (! isset($found['amount']) && isset($found['debit'], $found['credit'])) {
            $suggested['debit_column'] = $found['debit'];
            $suggested['credit_column'] = $found['credit'];
            $amounts = [...$values('debit'), ...$values('credit')];
        }
        $separators = array_filter(CsvProfile::DECIMAL_SEPARATORS, fn (string $decimal): bool => self::reads($amounts, $decimal));
        if (count($separators) === 1) {
            $suggested['decimal_separator'] = reset($separators);
        }

        return $suggested;
    }

    /**
     * The delimiter that gives the same number of columns, two at least, on the first lines, the
     * leading lines to skip for that to happen, and those first lines. Null when no delimiter does,
     * or when several do.
     *
     * @return array{string, int, list<list<string>>}|null
     */
    private static function layout(string $content, string $encoding): ?array
    {
        for ($skipLines = 0; $skipLines <= self::MAX_SKIPPED_LINES; $skipLines++) {
            $found = [];
            foreach (CsvProfile::DELIMITERS as $delimiter) {
                try {
                    $rows = CsvReader::sample($content, $delimiter, $encoding, false, $skipLines, self::ROWS)['rows'];
                } catch (UnreadableStatement) {
                    continue;
                }
                $widths = array_unique(array_map('count', $rows));
                if (count($rows) >= 2 && count($widths) === 1 && $widths[0] >= 2) {
                    $found[] = [$delimiter, $skipLines, $rows];
                }
            }
            if ($found !== []) {
                return count($found) === 1 ? $found[0] : null;
            }
        }

        return null;
    }

    /**
     * The separators of the amounts of a statement, when a single pair reads every amount of the file:
     * the decimal separator and the thousands separator ('' when no amount is written with one).
     * Unlike suggest(), which looks at the first lines, every amount of the file is read — a group of
     * thousands is often on a few lines only — and the spaces a bank may write count as the plain one.
     * Empty when the columns of amounts are not known, or when the amounts leave a doubt ("1,234"
     * alone, two ways of writing in one file): the user then chooses.
     *
     * @param  array<string, mixed>  $suggested  what suggest() gave for this content
     * @return array{decimal_separator: string, thousands_separator: string}|array{}
     */
    public static function separators(string $content, array $suggested): array
    {
        $columns = array_filter([$suggested['amount_column'] ?? null, $suggested['debit_column'] ?? null, $suggested['credit_column'] ?? null], is_string(...));
        if ($columns === [] || ! isset($suggested['delimiter'])) {
            return [];
        }
        try {
            $table = CsvReader::sample($content, (string) $suggested['delimiter'], (string) $suggested['encoding'], true, (int) $suggested['skip_lines'], CsvReader::MAX_LINES);
        } catch (UnreadableStatement) {
            return [];
        }
        $amounts = [];
        foreach ($columns as $column) {
            $rank = array_search($column, $table['columns'], true);
            if ($rank === false) {
                return [];
            }
            foreach ($table['rows'] as $cells) {
                $amount = CsvReader::spaces($cells[$rank] ?? '');
                if ($amount !== '') {
                    $amounts[] = $amount;
                }
            }
        }

        $found = [];
        foreach (CsvProfile::DECIMAL_SEPARATORS as $decimal) {
            $thousands = self::thousands($amounts, $decimal);
            if ($thousands !== null) {
                $found[] = ['decimal_separator' => $decimal, 'thousands_separator' => $thousands];
            }
        }

        return count($found) === 1 ? $found[0] : [];
    }

    /**
     * Whether every amount can be read with this decimal separator and one same thousands separator,
     * the decimal separator being actually written in one of them at least.
     *
     * @param  list<string>  $amounts
     */
    private static function reads(array $amounts, string $decimal): bool
    {
        return self::thousands($amounts, $decimal) !== null;
    }

    /**
     * The thousands separator with which every amount is read, given the decimal separator — the
     * decimal separator being actually written in one amount at least. None ('') comes first: a
     * separator is named only when an amount is written with it, and then no other reads that amount.
     * Null when no separator reads them all.
     *
     * @param  list<string>  $amounts
     */
    private static function thousands(array $amounts, string $decimal): ?string
    {
        if (! str_contains(implode('', $amounts), $decimal)) {
            return null;
        }
        foreach (CsvProfile::THOUSANDS_SEPARATORS as $thousands) {
            if ($thousands !== $decimal && collect($amounts)->every(fn (string $amount): bool => CsvReader::cents($amount, $decimal, $thousands) !== null)) {
                return $thousands;
            }
        }

        return null;
    }
}
