<?php

namespace App\Imports;

use App\Enums\RowMatch;
use DateTimeImmutable;

/**
 * Compares the lines of a statement with the register of one account (docs/FINANCE.md R-15).
 * Transposed from the reconciliation of Actual Budget (loot-core, server/accounts/sync.ts): exact
 * bank identifier first, then looser criteria; adapted so that nothing but a bank reference
 * removes a line without the user seeing it.
 *
 * Four passes, each on the lines the previous ones left:
 *  1. same bank reference as a line imported earlier                  → certain (or deleted);
 *  2. same date, amount and label as a line imported earlier, as the bank gave them, even if the
 *     transaction was corrected since                                 → probable (or deleted);
 *  3. same date, amount and label as a transaction of the register    → probable;
 *  4. same amount, within DAYS days, as a transaction entered by hand and never tied to a
 *     statement: probable when the pair is unique both ways, ambiguous otherwise.
 *
 * Multiplicity is kept by counting: k identical lines against m identical transactions tie
 * min(k, m) of them, and the others are new. A transaction is tied to one line at most. The
 * answer depends on what the file holds, not on the order of its lines.
 */
final class Matcher
{
    /** A manual entry is rarely dated like the bank dates the operation: same window as Actual Budget. */
    public const DAYS = 7;

    /**
     * @param  list<array{position: int, booked_on: string, amount_cents: int, label: string, reference: ?string}>  $lines  the valid lines of the statement
     * @param  list<array{id: string, booked_on: string, amount_cents: int, label: string, deleted: bool}>  $transactions  the ordinary transactions of the account, removed ones included
     * @param  list<array{transaction_id: string, booked_on: string, amount_cents: int, label: string, reference: ?string}>  $imported  the lines of earlier confirmed imports, with the transaction each was tied to
     * @return array<int, array{0: RowMatch, 1: list<string>}> by position: the classification and the transactions it rests on
     */
    public static function classify(array $lines, array $transactions, array $imported): array
    {
        usort($lines, fn (array $a, array $b) => $a['position'] <=> $b['position']);
        usort($transactions, fn (array $a, array $b) => [$a['deleted'], $a['id']] <=> [$b['deleted'], $b['id']]);   // live ones first
        $known = array_column($transactions, null, 'id');

        $byReference = $byBankPrint = $tied = [];
        foreach ($imported as $earlier) {
            if (! isset($known[$earlier['transaction_id']])) {
                continue;
            }
            $tied[$earlier['transaction_id']] = true;
            if ($earlier['reference'] !== null) {
                $byReference[$earlier['reference']][$earlier['transaction_id']] = true;
            }
            $byBankPrint[self::print($earlier)][$earlier['transaction_id']] = true;
        }
        $byPrint = [];
        foreach ($transactions as $transaction) {
            if (! $transaction['deleted']) {
                $byPrint[self::print($transaction)][$transaction['id']] = true;
            }
        }

        $result = $claimed = [];
        $rank = array_flip(array_column($transactions, 'id'));
        // Takes the first of these transactions not tied yet, live ones first.
        $claim = function (array $ids) use (&$claimed, $rank): ?string {
            $ids = array_map(strval(...), array_keys($ids));
            usort($ids, fn (string $a, string $b) => $rank[$a] <=> $rank[$b]);
            foreach ($ids as $id) {
                if (! isset($claimed[$id])) {
                    $claimed[$id] = true;

                    return $id;
                }
            }

            return null;
        };

        $passes = [
            [RowMatch::Certain, fn (array $line) => $line['reference'] === null ? [] : ($byReference[$line['reference']] ?? [])],
            [RowMatch::Probable, fn (array $line) => $byBankPrint[self::print($line)] ?? []],
            [RowMatch::Probable, fn (array $line) => $byPrint[self::print($line)] ?? []],
        ];
        foreach ($passes as [$match, $candidates]) {
            foreach ($lines as $line) {
                if (isset($result[$line['position']])) {
                    continue;
                }
                $id = $claim($candidates($line));
                if ($id !== null) {
                    $result[$line['position']] = [$known[$id]['deleted'] ? RowMatch::Deleted : $match, [$id]];
                }
            }
        }

        // Pass 4: manual entries left, by amount and nearby date.
        $manual = [];
        foreach ($transactions as $transaction) {
            if (! $transaction['deleted'] && ! isset($claimed[$transaction['id']]) && ! isset($tied[$transaction['id']])) {
                $manual[$transaction['amount_cents']][] = $transaction;
            }
        }
        $near = $lineCount = [];
        foreach ($lines as $line) {
            if (isset($result[$line['position']])) {
                continue;
            }
            $near[$line['position']] = [];
            foreach ($manual[$line['amount_cents']] ?? [] as $transaction) {
                $distance = self::daysBetween($line['booked_on'], $transaction['booked_on']);
                if ($distance <= self::DAYS) {
                    $near[$line['position']][$transaction['id']] = $distance;
                    $lineCount[$transaction['id']] = ($lineCount[$transaction['id']] ?? 0) + 1;
                }
            }
        }
        foreach ($near as $position => $candidates) {
            asort($candidates);   // nearest date first; identifiers keep the order stable
            $ids = array_map(strval(...), array_keys($candidates));
            $result[$position] = match (true) {
                $ids === [] => [RowMatch::New, []],
                count($ids) === 1 && $lineCount[$ids[0]] === 1 => [RowMatch::Probable, $ids],
                default => [RowMatch::Ambiguous, $ids],
            };
        }

        ksort($result);

        return $result;
    }

    /**
     * What identifies an operation when the bank gives no reference: its day, its amount and its
     * label, compared without regard to case or spacing.
     *
     * @param  array{booked_on: string, amount_cents: int, label: string, ...}  $operation
     */
    private static function print(array $operation): string
    {
        $label = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $operation['label'])));

        return $operation['booked_on'].'|'.$operation['amount_cents'].'|'.$label;
    }

    public static function daysBetween(string $a, string $b): int
    {
        // DateInterval counts whole days as an integer.
        return (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }
}
