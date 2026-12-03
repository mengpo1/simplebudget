<?php

namespace App\Loans;

use App\Finance\Money;
use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\CsvSniffer;
use App\Imports\UnreadableStatement;
use App\Models\Loan;
use Illuminate\Support\Str;

/**
 * Reads the repayment schedule a lender gives as a CSV file (DF-031). A thin adapter over the
 * reading of bank statements (App\Imports): the same cutting into columns, the same encodings, the
 * same strict reading of a day and of an amount — exactly as the person says they are written, or
 * not at all. Nothing is guessed, rounded or put right: a line that cannot be read blocks the
 * import, and what does not add up is shown for the person to judge.
 *
 * Nothing is written here, and a schedule never makes a line of the register: Loan::replaceSchedule()
 * takes the instalments read once a person has seen them and confirmed. CSV only — no PDF, no
 * image, no other format.
 */
final class ScheduleImport
{
    /** A loan has 600 instalments at most; a lender's file may add a few lines to them, not thousands. */
    public const MAX_ROWS = 1000;

    /** What a column may hold. The first three are needed; the others are read when the file has them. */
    public const ROLES = [
        'date' => 'Date de l’échéance', 'principal' => 'Capital amorti', 'interest' => 'Intérêts',
        'insurance' => 'Assurance', 'fees' => 'Frais', 'balance' => 'Capital restant dû', 'total' => 'Total de l’échéance',
    ];

    private const NEEDED = ['date', 'principal', 'interest'];

    /** Usual header names of each role, lower case and without accents: a help to fill the form in, never a reading. */
    private const HEADERS = [
        'date' => '/^(date|echeance$)/', 'principal' => '/^(capital (amorti|rembourse)|amortissement|capital$|principal)/', 'interest' => '/^interet/',
        'insurance' => '/^assurance/', 'fees' => '/^frais/', 'balance' => '/(restant|^crd)/', 'total' => '/^(total|montant|mensualite)/',
    ];

    /**
     * How the file seems to be written, for the form where a person says it: the layout the reading
     * of statements suggests, and the column of each role when exactly one bears one of its usual names.
     *
     * @return array<string, string> every setting of read(), as form fields
     */
    public static function suggest(string $content): array
    {
        $found = CsvSniffer::suggest($content);
        $settings = [
            'delimiter' => (string) ($found['delimiter'] ?? ';'), 'encoding' => (string) $found['encoding'],
            'has_header' => ($found['has_header'] ?? true) ? '1' : '0', 'skip_lines' => (string) $found['skip_lines'],
            'date_format' => (string) ($found['date_format'] ?? 'd/m/Y'), 'decimal_separator' => (string) ($found['decimal_separator'] ?? ','), 'thousands_separator' => '',
        ] + array_fill_keys(array_keys(self::ROLES), '');

        try {
            $columns = self::columns($content, $settings);
        } catch (UnreadableStatement) {
            return $settings;
        }
        foreach (self::HEADERS as $role => $pattern) {
            $named = array_values(array_filter($columns, fn (string $column): bool => preg_match($pattern, Str::lower(Str::ascii($column))) === 1));
            if (count($named) === 1) {
                $settings[$role] = $named[0];
            }
        }

        return $settings;
    }

    /**
     * The names of the columns of the file as these settings cut it: its headers, or ranks from 1.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function columns(string $content, array $settings): array
    {
        return self::table($content, $settings, 1)['columns'];
    }

    /**
     * The instalments the file holds, in its order, each with what blocks it and what does not add up.
     *
     * Blocking, line by line: a day or an amount that is missing or cannot be read as stated, an
     * amount below zero or beyond what a loan holds, a day before the one of the line above.
     * Signalled, and left to the person: a total that is not the sum of its parts; what is left to
     * repay that is not what was left less the principal repaid; and, for the whole file, parts of
     * principal that do not add up to what was borrowed, or a number of instalments that is not the
     * one the loan was taken for.
     *
     * What is left to repay after each instalment is the figure of the file when it gives one —
     * the schedule of the lender is followed as it is — and plain subtraction otherwise.
     *
     * @param  array<string, mixed>  $settings
     * @return array{rows: list<array{position: int, due_on: ?string, principal: ?int, interest: ?int, insurance: ?int, fees: ?int, balance: ?int, total: ?int, errors: list<string>, warnings: list<string>}>, blocking: int, warnings: list<string>}
     */
    public static function read(string $content, array $settings, Loan $loan): array
    {
        $table = self::table($content, $settings, self::MAX_ROWS + 1);
        if (count($table['rows']) > self::MAX_ROWS) {
            throw new UnreadableStatement('Ce fichier contient plus de '.self::MAX_ROWS.' lignes : ce n’est pas l’échéancier d’un crédit.');
        }
        [$format, $decimal, $thousands] = [self::text($settings, 'date_format'), self::text($settings, 'decimal_separator'), self::text($settings, 'thousands_separator')];
        if (! in_array($format, CsvProfile::DATE_FORMATS, true) || ! in_array($decimal, CsvProfile::DECIMAL_SEPARATORS, true)
            || ! in_array($thousands, CsvProfile::THOUSANDS_SEPARATORS, true) || $thousands === $decimal) {
            throw new UnreadableStatement('Ces réglages ne permettent pas de lire le fichier : vérifiez le format des dates et les séparateurs des montants.');
        }
        // Where each role is read: a column of the file, chosen once.
        $at = [];
        foreach (self::ROLES as $role => $name) {
            $column = self::text($settings, $role);
            $rank = $column === '' ? false : array_search($column, $table['columns'], true);
            if ($column === '' ? in_array($role, self::NEEDED, true) : ($rank === false || in_array($rank, $at, true))) {
                throw new UnreadableStatement($column === ''
                    ? "Indiquez la colonne « {$name} »."
                    : "La colonne choisie pour « {$name} » est absente du fichier, ou déjà choisie pour autre chose.");
            }
            if ($rank !== false) {
                $at[$role] = $rank;
            }
        }

        $rows = [];
        [$left, $earlier, $principal, $blocking] = [$loan->principal_cents, null, 0, 0];
        foreach ($table['rows'] as $position => $cells) {
            $cell = fn (string $role): string => isset($at[$role]) ? trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $cells[$at[$role]] ?? '')) : '';
            $errors = $warnings = [];

            $day = CsvReader::date($cell('date'), $format);
            if ($day === null) {
                $errors[] = $cell('date') === '' ? 'Date absente.' : 'Date illisible.';
            } elseif ($earlier !== null && $day->lt($earlier)) {
                $errors[] = 'Date antérieure à celle de la ligne précédente.';
            }
            $amounts = [];
            foreach (array_slice(self::ROLES, 1) as $role => $name) {
                $text = $cell($role);
                $cents = $text === '' ? null : CsvReader::cents($text, $decimal, $thousands);
                $errors = [...$errors, ...match (true) {
                    $text === '' => in_array($role, self::NEEDED, true) ? ["{$name} : montant absent."] : [],
                    $cents === null => ["{$name} : montant illisible."],
                    $cents < 0 => ["{$name} : montant négatif."],
                    $cents > Loan::MAX_CENTS => ["{$name} : montant trop grand."],
                    default => [],
                }];
                // A part the file does not give for this line is nothing; a total or a balance it does not give is unknown.
                $amounts[$role] = $cents ?? ($text === '' && in_array($role, ['insurance', 'fees'], true) ? 0 : null);
            }

            if ($errors === []) {
                $sum = $amounts['principal'] + $amounts['interest'] + $amounts['insurance'] + $amounts['fees'];
                if ($amounts['total'] !== null && $amounts['total'] !== $sum) {
                    $warnings[] = 'Total différent de la somme des parts ('.Money::format($sum).').';
                }
                if ($amounts['balance'] !== null && $amounts['balance'] !== $left - $amounts['principal']) {
                    $warnings[] = 'Capital restant dû différent du précédent moins le capital amorti ('.Money::format($left - $amounts['principal']).').';
                }
                $amounts['balance'] ??= max(0, $left - $amounts['principal']);
                [$left, $earlier, $principal] = [$amounts['balance'], $day, $principal + $amounts['principal']];
            } else {
                $blocking++;
            }
            $rows[] = [
                'position' => $position + 1, 'due_on' => $day?->toDateString(), 'principal' => $amounts['principal'], 'interest' => $amounts['interest'],
                'insurance' => $amounts['insurance'], 'fees' => $amounts['fees'], 'balance' => $amounts['balance'], 'total' => $amounts['total'],
                'errors' => $errors, 'warnings' => $warnings,
            ];
        }

        $warnings = [];
        if ($blocking === 0 && $principal !== $loan->principal_cents) {
            $warnings[] = 'La somme des capitaux amortis ('.Money::format($principal).') diffère du capital emprunté ('.Money::format($loan->principal_cents).').';
        }
        if ($blocking === 0 && count($rows) !== $loan->instalments) {
            $warnings[] = 'Le fichier compte '.count($rows).' échéance(s) ; la durée déclarée du crédit en compte '.$loan->instalments.'.';
        }

        return ['rows' => $rows, 'blocking' => $blocking, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{columns: list<string>, rows: list<list<string>>}
     */
    private static function table(string $content, array $settings, int $rows): array
    {
        $skip = self::text($settings, 'skip_lines');
        if ($skip !== '' && (! ctype_digit($skip) || strlen($skip) > 3)) {
            throw new UnreadableStatement('Ces réglages ne permettent pas de lire le fichier.');
        }

        return CsvReader::sample($content, self::text($settings, 'delimiter'), self::text($settings, 'encoding'), self::text($settings, 'has_header') === '1', (int) $skip, $rows);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function text(array $settings, string $key): string
    {
        return is_string($settings[$key] ?? null) ? $settings[$key] : '';
    }
}
