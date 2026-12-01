<?php

namespace App\Imports;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use InvalidArgumentException;
use League\Csv\Reader;

/**
 * Reads the CSV export of a bank exactly as its profile says. Nothing is guessed: a date or an
 * amount that is not written the way the profile declares makes its line invalid, it is never
 * interpreted another way, rounded or replaced (docs/FINANCE.md R-14). Identical lines are all kept.
 */
final class CsvReader
{
    public const MAX_LINES = 20000;

    /** No bank statement comes near these: beyond them the file is something else, and costly to read. */
    private const MAX_COLUMNS = 50;

    private const MAX_CELL_BYTES = 2000;

    private const MAX_HEADER_BYTES = 80;

    private const FIRST_YEAR = 1900;

    private const LAST_YEAR = 2199;

    private const MAX_TEXT_LENGTH = 255;

    public static function read(string $content, CsvProfile $profile): Statement
    {
        $table = self::table($content, $profile->delimiter, $profile->encoding, $profile->hasHeader, $profile->skipLines, self::MAX_LINES + 1);
        if (count($table['rows']) > self::MAX_LINES) {
            throw new UnreadableStatement(sprintf('Le fichier contient plus de %d lignes : exportez une période plus courte.', self::MAX_LINES));
        }

        // The message names the role of the missing column, never its name: a name can come from a file.
        $roles = [
            'de date' => [$profile->dateColumn],
            'de libellé' => $profile->labelColumns,
            'de montant' => [$profile->amountColumn],
            'de débit' => [$profile->debitColumn],
            'de crédit' => [$profile->creditColumn],
            'de référence' => [$profile->referenceColumn],
        ];
        foreach ($roles as $role => $columns) {
            foreach ($columns as $column) {
                if ($column !== null && ! in_array($column, $table['columns'], true)) {
                    throw new UnreadableStatement("La colonne {$role} indiquée par le profil est absente du fichier.");
                }
            }
        }

        $doubtfulDebit = self::doubtfulDebitSign($table, $profile);
        $lines = [];
        foreach ($table['rows'] as $index => $cells) {
            $lines[] = self::line($index + 1, $cells, $table['columns'], $profile, $doubtfulDebit);
        }

        return new Statement($lines);
    }

    /**
     * A debit column holds amounts written all positive or all negative, depending on the bank.
     * When a file mixes both, one of the two ways means the opposite (a reversal), and nothing
     * says which: the rarer sign is doubtful (1 or -1), or both when they are as many (0).
     * Null when the file writes its debits one way only.
     *
     * @param  array{columns: list<string>, rows: list<list<string>>}  $table
     */
    private static function doubtfulDebitSign(array $table, CsvProfile $profile): ?int
    {
        $index = $profile->debitColumn === null ? false : array_search($profile->debitColumn, $table['columns'], true);
        if ($index === false) {
            return null;
        }
        $signs = [1 => 0, -1 => 0];
        foreach ($table['rows'] as $cells) {
            $cents = self::cents($cells[$index] ?? '', $profile->decimalSeparator, $profile->thousandsSeparator);
            if ($cents !== null && $cents !== 0) {
                $signs[$cents <=> 0]++;
            }
        }

        return match (true) {
            $signs[1] === 0 || $signs[-1] === 0 => null,
            $signs[1] === $signs[-1] => 0,
            default => $signs[1] < $signs[-1] ? 1 : -1,
        };
    }

    /**
     * The names of the columns (headers, or "1", "2"… without a header line) and the first data
     * lines as they are in the file, for the screen where the user chooses the columns. The settings
     * come from a form: like an unreadable file, unknown ones are refused with UnreadableStatement.
     *
     * @return array{columns: list<string>, rows: list<list<string>>}
     */
    public static function sample(string $content, string $delimiter, string $encoding, bool $hasHeader, int $skipLines, int $rows = 5): array
    {
        if (! in_array($delimiter, CsvProfile::DELIMITERS, true) || ! in_array($encoding, CsvProfile::ENCODINGS, true) || $skipLines < 0 || $rows < 1) {
            throw new UnreadableStatement('Ces réglages ne permettent pas de lire le fichier.');
        }

        return self::table($content, $delimiter, $encoding, $hasHeader, $skipLines, $rows);
    }

    /**
     * Refuses a content that is not text in any encoding a profile can declare (an image, a
     * spreadsheet, an archive…), before any profile is chosen.
     */
    public static function assertText(string $content): void
    {
        foreach (CsvProfile::ENCODINGS as $encoding) {
            try {
                self::utf8($content, $encoding);

                return;
            } catch (UnreadableStatement) {
                // Not this encoding: try the next one.
            }
        }

        throw new UnreadableStatement('Ce fichier n’est pas un fichier texte : exportez le relevé au format CSV ou OFX.');
    }

    /**
     * The content converted from the declared encoding to valid UTF-8, without byte order mark.
     * Refused: bytes that the encoding does not define, a byte order mark that contradicts it, and
     * control characters (a binary file, or a text in another encoding). Also used by OfxReader.
     */
    public static function utf8(string $content, string $encoding): string
    {
        [$mark, $markLength] = match (true) {
            str_starts_with($content, "\xEF\xBB\xBF") => ['UTF-8', 3],
            str_starts_with($content, "\xFF\xFE") => ['UTF-16LE', 2],
            str_starts_with($content, "\xFE\xFF") => ['UTF-16BE', 2],
            default => [null, 0],
        };
        $body = substr($content, $markLength);
        // UTF-16 is read in the byte order its mark gives; without a mark the order would be a guess.
        $source = $encoding === 'UTF-16' ? (string) $mark : $encoding;

        $compatible = match ($encoding) {
            'UTF-8' => ($mark ?? 'UTF-8') === 'UTF-8' && mb_check_encoding($body, 'UTF-8'),
            'UTF-16' => str_starts_with($source, 'UTF-16') && mb_check_encoding($body, $source),
            'Windows-1252' => $mark === null && preg_match('/[\x81\x8D\x8F\x90\x9D]/', $body) !== 1,
            'ISO-8859-1' => $mark === null && preg_match('/[\x80-\x9F]/', $body) !== 1,
            default => throw new InvalidArgumentException('Encodage inconnu.'),
        };
        $text = $compatible ? (string) mb_convert_encoding($body, 'UTF-8', $source) : '';

        if (! $compatible || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            throw new UnreadableStatement("Le fichier n’est pas un texte encodé en {$encoding} : choisissez un autre encodage ou vérifiez le fichier.");
        }

        return $text;
    }

    /**
     * The day written in $text, strictly in $format (one of CsvProfile::DATE_FORMATS): a real day
     * of the calendar, between 1900 and 2199, written exactly as the format writes it ("1/2/2026"
     * is not d/m/Y). Null otherwise: no other reading is tried.
     */
    public static function date(string $text, string $format): ?CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!'.$format, $text);
        } catch (InvalidFormatException) {
            return null;
        }
        // "31/02/2026" is parsed as the 3rd of March: writing the date back shows the difference.
        if ($date === null || $date->format($format) !== $text || $date->year < self::FIRST_YEAR || $date->year > self::LAST_YEAR) {
            return null;
        }

        return $date;
    }

    /**
     * "1 234,56" → 123456, strictly with the separators given ('' = no thousands separator; a space
     * also stands for the non-breaking spaces). Tolerated around the number: one sign, in front or
     * behind ("-12,50", "12,50-", "−12,50"), the euro ("€", "EUR") and spaces. Null for anything
     * else — a third decimal, an undeclared separator, an ill-formed group: an amount is never
     * rounded or read another way.
     */
    public static function cents(string $text, string $decimalSeparator, string $thousandsSeparator): ?int
    {
        $text = trim(str_replace(["\u{00A0}", "\u{202F}", "\u{2212}"], [' ', ' ', '-'], $text));
        if (strlen($text) > 40) {
            return null;   // no amount is that long, and matching a very long text is costly
        }
        $grouped = $thousandsSeparator === '' ? '' : '[0-9]{1,3}(?:'.preg_quote($thousandsSeparator, '/').'[0-9]{3})+|';
        $pattern = '/^([+-]?) *(?:€|EUR)? *([+-]?) *('.$grouped.'[0-9]+)(?:'.preg_quote($decimalSeparator, '/').'([0-9]{1,2}))? *([+-]?) *(?:€|EUR)?$/i';
        if (preg_match($pattern, $text, $parts) !== 1) {
            return null;
        }

        $parts += [4 => '', 5 => ''];
        $signs = $parts[1].$parts[2].$parts[5];
        $units = str_replace($thousandsSeparator, '', $parts[3]);
        if (strlen($signs) > 1 || strlen($units) > 15) {
            return null;
        }
        $cents = (int) $units * 100 + (int) str_pad($parts[4], 2, '0');

        return $signs === '-' ? -$cents : $cents;
    }

    /**
     * A label as every reader gives it: spaces of any kind collapsed, trimmed, 255 characters at most.
     */
    public static function label(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text)), 0, self::MAX_TEXT_LENGTH);
    }

    /**
     * The bank's own identifier of an operation: trimmed, 255 characters at most, null when empty.
     */
    public static function reference(string $text): ?string
    {
        $reference = mb_substr(trim($text), 0, self::MAX_TEXT_LENGTH);

        return $reference === '' ? null : $reference;
    }

    /**
     * The columns and the data lines of the file, empty lines left out, $limit lines at most.
     *
     * @return array{columns: list<string>, rows: list<list<string>>}
     */
    private static function table(string $content, string $delimiter, string $encoding, bool $hasHeader, int $skipLines, int $limit): array
    {
        if (trim($content) === '') {
            throw new UnreadableStatement('Le fichier est vide.');
        }
        // CR and CRLF line ends become LF (PHP no longer detects lone CR), then the preamble goes.
        $text = (string) preg_replace('/\r\n?/', "\n", self::utf8($content, $encoding));
        $text = explode("\n", $text, $skipLines + 1)[$skipLines] ?? '';
        // Before anything is parsed: a line longer than the widest statement accepted is not read at all.
        for ($start = 0, $length = strlen($text); $start < $length; $start = $end + 1) {
            $next = strpos($text, "\n", $start);
            $end = $next === false ? $length : $next;
            if ($end - $start > self::MAX_COLUMNS * self::MAX_CELL_BYTES) {
                throw new UnreadableStatement('Une ligne de ce fichier est trop longue pour un relevé : vérifiez le séparateur et les guillemets.');
            }
        }

        $columns = [];
        $rows = [];
        foreach (Reader::fromString($text)->setDelimiter($delimiter)->setEscape('') as $record) {
            $record = array_map('strval', array_values($record));
            if (count($record) > self::MAX_COLUMNS) {
                throw new UnreadableStatement('Ce fichier a trop de colonnes pour être un relevé.');
            }
            if ($record !== [] && max(array_map('strlen', $record)) > self::MAX_CELL_BYTES) {
                throw new UnreadableStatement('Une cellule de ce fichier est trop longue pour un relevé : vérifiez le séparateur et les guillemets.');
            }
            if (trim(implode('', $record)) === '') {
                continue;
            }
            if ($columns === []) {
                if ($hasHeader && max(array_map('strlen', $record)) > self::MAX_HEADER_BYTES) {
                    throw new UnreadableStatement('Un nom de colonne de ce fichier est trop long : vérifiez le nombre de lignes à ignorer.');
                }
                $columns = self::columns($record, $hasHeader);
                if ($hasHeader) {
                    continue;
                }
            }
            $rows[] = $record;
            if (count($rows) >= $limit) {
                break;
            }
        }
        if ($rows === []) {
            throw new UnreadableStatement('Le fichier ne contient aucune opération.');
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * The names of the columns: the header cells, or the ranks from 1 without a header. An empty or
     * repeated header name is replaced by the rank of its column.
     *
     * @param  list<string>  $record  the first line read
     * @return list<string>
     */
    private static function columns(array $record, bool $hasHeader): array
    {
        $columns = [];
        foreach ($record as $index => $cell) {
            $name = $hasHeader ? trim($cell) : '';
            $columns[] = $name === '' || in_array($name, $columns, true) ? (string) ($index + 1) : $name;
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw new UnreadableStatement('Plusieurs colonnes du fichier portent le même nom.');
        }

        return $columns;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $columns
     */
    private static function line(int $position, array $cells, array $columns, CsvProfile $profile, ?int $doubtfulDebit = null): StatementLine
    {
        $raw = [];
        $errors = [];
        foreach ($cells as $index => $cell) {
            if (isset($columns[$index])) {
                $raw[$columns[$index]] = $cell;
            } elseif (trim($cell) !== '') {
                // A value beyond the known columns: the cells may be shifted, so nothing is trusted.
                $raw += [(string) ($index + 1) => $cell];
                $errors['columns'] = 'Nombre de colonnes inattendu.';
            }
        }
        $cell = fn (?string $column): string => $column === null ? '' : ($raw[$column] ?? '');

        $dateText = trim($cell($profile->dateColumn));
        $bookedOn = self::date($dateText, $profile->dateFormat);
        if ($bookedOn === null) {
            $errors[] = $dateText === '' ? 'Date absente.' : 'Date illisible.';
        }

        $amount = self::amount($cell, $profile, $doubtfulDebit);
        if (is_string($amount)) {
            $errors[] = $amount;
        }

        return new StatementLine(
            position: $position,
            bookedOn: $bookedOn,
            amountCents: is_int($amount) ? $amount : null,
            label: self::label(implode(' ', array_map($cell, $profile->labelColumns))),
            reference: self::reference($cell($profile->referenceColumn)),
            raw: $raw,
            error: $errors === [] ? null : implode(' ', $errors),
        );
    }

    /**
     * The signed cents of a line (positive = money in), or the reason why they cannot be read.
     *
     * @param  callable(?string): string  $cell
     */
    private static function amount(callable $cell, CsvProfile $profile, ?int $doubtfulDebit = null): int|string
    {
        // Null: the cell is empty. False: it is not an amount.
        $read = function (?string $column) use ($cell, $profile): int|false|null {
            $text = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $cell($column)));

            return $text === '' ? null : (self::cents($text, $profile->decimalSeparator, $profile->thousandsSeparator) ?? false);
        };

        if ($profile->amountColumn !== null) {
            $amount = $read($profile->amountColumn);

            return match (true) {
                $amount === null => 'Montant absent.',
                $amount === false => 'Montant illisible.',
                default => $profile->invertSign ? -$amount : $amount,
            };
        }

        $debit = $read($profile->debitColumn);
        $credit = $read($profile->creditColumn);

        return match (true) {
            $debit === false || $credit === false => 'Montant illisible.',
            $debit === null && $credit === null => 'Montant absent.',
            (int) $debit !== 0 && (int) $credit !== 0 => 'Débit et crédit renseignés tous les deux.',
            (int) $credit < 0 => 'Crédit négatif.',
            (int) $debit !== 0 && $doubtfulDebit !== null && ($doubtfulDebit === 0 || ((int) $debit <=> 0) === $doubtfulDebit) => 'Débit de signe inhabituel dans ce fichier : sens incertain.',
            // Money out is negative whichever way the bank writes its debit column ("12,00" or "-12,00"),
            // as long as the file writes it one way.
            default => (int) $credit + min((int) $debit, -(int) $debit),
        };
    }
}
