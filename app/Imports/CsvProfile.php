<?php

namespace App\Imports;

use InvalidArgumentException;

/**
 * How to read the CSV export of one bank: everything is stated, nothing is guessed while reading.
 * Columns are named by their header when the file has one ("Date opération"), otherwise by their
 * rank from 1 ("1", "2"…). App\Imports\CsvSniffer may suggest values; the user confirms them.
 */
final readonly class CsvProfile
{
    public const DELIMITERS = [',', ';', "\t"];

    public const ENCODINGS = ['UTF-8', 'Windows-1252', 'ISO-8859-1', 'UTF-16'];

    /** PHP date formats offered; day first is the French usage, the ISO form is unambiguous. */
    public const DATE_FORMATS = ['d/m/Y', 'd/m/y', 'd-m-Y', 'd.m.Y', 'Y-m-d', 'Ymd', 'm/d/Y'];

    public const DECIMAL_SEPARATORS = [',', '.'];

    /** Empty string: no thousands separator. A space also stands for the no-break spaces and, in a statement, for the thin one. */
    public const THOUSANDS_SEPARATORS = ['', ' ', '.', ',', "'"];

    /** How a bank writes money out in its debit column: "12,00" or "-12,00". Stated, never deduced from the file. */
    public const DEBIT_SIGNS = ['positive', 'negative'];

    /**
     * @param  string  $delimiter  one of DELIMITERS
     * @param  string  $encoding  one of ENCODINGS
     * @param  bool  $hasHeader  whether the first line read holds the names of the columns
     * @param  int  $skipLines  lines to ignore before the header (or before the first data line)
     * @param  string  $dateFormat  one of DATE_FORMATS
     * @param  string  $decimalSeparator  one of DECIMAL_SEPARATORS
     * @param  string  $thousandsSeparator  one of THOUSANDS_SEPARATORS, different from the decimal separator
     * @param  string  $dateColumn  column of the date of the operation
     * @param  list<string>  $labelColumns  columns joined, in this order, to make the label
     * @param  string|null  $amountColumn  column of the signed amount; null when debit and credit are apart
     * @param  string|null  $debitColumn  column of the amounts leaving the account
     * @param  string|null  $creditColumn  column of the amounts entering the account
     * @param  bool  $invertSign  with a single amount column: true when the bank writes money out as positive
     * @param  string|null  $referenceColumn  column of a reference given by the bank, when there is one: kept with each line
     * @param  string|null  $debitSign  with debit and credit columns: one of DEBIT_SIGNS, the way this bank writes its debits
     * @param  bool  $referenceIsUnique  true only when the user states that the reference column holds an identifier
     *                                   unique to each operation: only then may it make a duplicate certain (R-15)
     */
    public function __construct(
        public string $delimiter,
        public string $encoding,
        public bool $hasHeader,
        public int $skipLines,
        public string $dateFormat,
        public string $decimalSeparator,
        public string $thousandsSeparator,
        public string $dateColumn,
        public array $labelColumns,
        public ?string $amountColumn = null,
        public ?string $debitColumn = null,
        public ?string $creditColumn = null,
        public bool $invertSign = false,
        public ?string $referenceColumn = null,
        public ?string $debitSign = null,
        public bool $referenceIsUnique = false,
    ) {
        $problem = match (true) {
            ! in_array($delimiter, self::DELIMITERS, true) => 'séparateur de colonnes inconnu',
            ! in_array($encoding, self::ENCODINGS, true) => 'encodage inconnu',
            $skipLines < 0 || $skipLines > 100 => 'nombre de lignes à ignorer invalide',
            ! in_array($dateFormat, self::DATE_FORMATS, true) => 'format de date inconnu',
            ! in_array($decimalSeparator, self::DECIMAL_SEPARATORS, true) => 'séparateur décimal inconnu',
            ! in_array($thousandsSeparator, self::THOUSANDS_SEPARATORS, true) => 'séparateur de milliers inconnu',
            $thousandsSeparator === $decimalSeparator => 'le séparateur de milliers et le séparateur décimal sont identiques',
            $dateColumn === '' => 'colonne de date absente',
            $labelColumns === [] => 'colonne de libellé absente',
            ($amountColumn === null) === ($debitColumn === null && $creditColumn === null) => 'il faut soit une colonne de montant, soit des colonnes débit et crédit',
            $amountColumn === null && ($debitColumn === null || $creditColumn === null) => 'les colonnes débit et crédit vont ensemble',
            $amountColumn === null && ! in_array($debitSign, self::DEBIT_SIGNS, true) => 'indiquez si cette banque écrit ses débits en positif ou en négatif',
            default => null,
        };
        if ($problem !== null) {
            throw new InvalidArgumentException("Profil d’import invalide : {$problem}.");
        }
    }

    /**
     * @param  array<string, mixed>  $settings  as stored by toArray()
     */
    public static function fromArray(array $settings): self
    {
        return new self(
            delimiter: (string) ($settings['delimiter'] ?? ''),
            encoding: (string) ($settings['encoding'] ?? ''),
            hasHeader: (bool) ($settings['has_header'] ?? true),
            skipLines: (int) ($settings['skip_lines'] ?? 0),
            dateFormat: (string) ($settings['date_format'] ?? ''),
            decimalSeparator: (string) ($settings['decimal_separator'] ?? ''),
            thousandsSeparator: (string) ($settings['thousands_separator'] ?? ''),
            dateColumn: (string) ($settings['date_column'] ?? ''),
            labelColumns: array_values(array_filter(array_map('strval', (array) ($settings['label_columns'] ?? [])), fn (string $column) => $column !== '')),
            amountColumn: self::column($settings['amount_column'] ?? null),
            debitColumn: self::column($settings['debit_column'] ?? null),
            creditColumn: self::column($settings['credit_column'] ?? null),
            invertSign: (bool) ($settings['invert_sign'] ?? false),
            referenceColumn: self::column($settings['reference_column'] ?? null),
            // Only a debit column has a way of being written.
            debitSign: self::column($settings['debit_column'] ?? null) !== null ? self::column($settings['debit_sign'] ?? null) : null,
            // Without a reference column there is nothing to trust.
            referenceIsUnique: self::column($settings['reference_column'] ?? null) !== null && (bool) ($settings['reference_is_unique'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'delimiter' => $this->delimiter,
            'encoding' => $this->encoding,
            'has_header' => $this->hasHeader,
            'skip_lines' => $this->skipLines,
            'date_format' => $this->dateFormat,
            'decimal_separator' => $this->decimalSeparator,
            'thousands_separator' => $this->thousandsSeparator,
            'date_column' => $this->dateColumn,
            'label_columns' => $this->labelColumns,
            'amount_column' => $this->amountColumn,
            'debit_column' => $this->debitColumn,
            'credit_column' => $this->creditColumn,
            'invert_sign' => $this->invertSign,
            'reference_column' => $this->referenceColumn,
            'debit_sign' => $this->debitSign,
            'reference_is_unique' => $this->referenceIsUnique,
        ];
    }

    private static function column(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
