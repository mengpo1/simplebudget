<?php

namespace App\Imports;

use App\Enums\RowMatch;
use DateTimeImmutable;

/**
 * Compares the lines of a statement with the register of one account (docs/FINANCE.md R-15).
 *
 * Inspired by the reconciliation of Actual Budget (loot-core, server/accounts/sync.ts) for its
 * principles only — the bank identifier first, then looser criteria within seven days, a
 * transaction taken once — and written anew: here nothing but a bank reference confirmed by the
 * date and the amount removes a line without the user deciding.
 *
 * Passes, each on the lines the previous ones left:
 *  1. same bank reference, same day and same amount as a line imported earlier  → certain (or deleted);
 *  2. same day, amount and label as a line imported earlier, as the bank gave them, even if the
 *     transaction was corrected since                                            → probable (or deleted);
 *  3. same day, amount and label as a transaction of the register                → probable;
 *  4. same amount, within DAYS days, as a transaction either entered by hand and never tied to a
 *     statement, or imported from a statement that covers the same days (the same operations
 *     exported again with other labels or other dates): probable when the pair is unique both
 *     ways, ambiguous otherwise.
 * Two different bank references never make a probable match: when the bank names two operations
 * differently, the user decides whether they are one (ambiguous).
 *
 * Multiplicity is kept by counting: k identical lines against m identical transactions tie
 * min(k, m) of them, and the others go on. A transaction is tied to one line at most. The
 * answer depends on what the file holds, not on the order of its lines.
 */
final class Matcher
{
    /** A manual entry is rarely dated like the bank dates the operation: same window as Actual Budget. */
    public const DAYS = 7;

    /**
     * @param  list<array{position: int, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference?: ?string}>  $lines  the valid lines of the statement; "reference" when it identifies the operation, "seen_reference" its text whatever its nature
     * @param  list<array{id: string, booked_on: string, amount_cents: int, label: string, deleted: bool}>  $transactions  the ordinary transactions of the account, removed ones included
     * @param  list<array{transaction_id: string, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference?: ?string}>  $imported  the lines of earlier confirmed imports, with the transaction each was tied to; "reference" when it identified the operation, "seen_reference" whatever its nature (only to know that a reference repeats)
     * @return array<int, array{0: RowMatch, 1: list<string>}> by position: the classification and the transactions it rests on
     */
    public static function classify(array $lines, array $transactions, array $imported): array
    {
        if ($lines === []) {
            return [];
        }
        usort($lines, fn (array $a, array $b) => $a['position'] <=> $b['position']);
        usort($transactions, fn (array $a, array $b) => [$a['deleted'], $a['id']] <=> [$b['deleted'], $b['id']]);   // live ones first
        $known = array_column($transactions, null, 'id');
        $rank = array_flip(array_column($transactions, 'id'));
        // The days the statement covers: an operation imported earlier and dated within them should be in it.
        $first = min(array_column($lines, 'booked_on'));
        $last = max(array_column($lines, 'booked_on'));

        // A reference names one operation. One that comes back on several lines of the statement, or
        // that earlier statements gave to several transactions, is something else (a card number, a
        // mandate): it proves nothing, and the lines that carry it are compared as if they had none.
        $uses = $owners = $carried = [];
        foreach ($lines as $line) {
            if ($line['reference'] !== null) {
                $uses[$line['reference']] = ($uses[$line['reference']] ?? 0) + 1;
            }
        }
        foreach ($imported as $earlier) {
            // Counted whatever the nature stated when that line was imported: a text that several
            // transactions carry repeats, even if nobody had called it an identifier yet.
            $seen = $earlier['seen_reference'] ?? $earlier['reference'];
            if ($seen !== null) {
                $owners[$seen][$earlier['transaction_id']] = true;
                $carried[$earlier['transaction_id']][$seen] = true;
            }
        }
        $reliable = fn (?string $reference): bool => $reference !== null && ($uses[$reference] ?? 0) <= 1 && count($owners[$reference] ?? []) <= 1;
        foreach ($lines as $index => $line) {
            if (! $reliable($line['reference'])) {
                $lines[$index]['reference'] = null;
            }
        }

        $byReference = $byBankPrint = $byPrint = $references = $tied = $tiedInPeriod = [];
        foreach ($imported as $earlier) {
            $id = $earlier['transaction_id'];
            if (! isset($known[$id])) {
                continue;
            }
            $tied[$id] = true;
            if ($earlier['booked_on'] >= $first && $earlier['booked_on'] <= $last) {
                $tiedInPeriod[$id] = true;
            }
            if ($reliable($earlier['reference'])) {
                $references[$id][$earlier['reference']] = true;
                $byReference[self::identity($earlier)][$id] = true;
            }
            $byBankPrint[self::print($earlier)][$id] = true;
        }
        foreach ($transactions as $transaction) {
            if (! $transaction['deleted']) {
                $byPrint[self::print($transaction)][$transaction['id']] = true;
            }
        }

        // The bank gave this line a reference, and gave another one to what this transaction was imported from.
        $namedOtherwise = fn (array $line, string $id): bool => $line['reference'] !== null
            && isset($references[$id]) && ! isset($references[$id][$line['reference']]);

        $result = $claimed = [];
        // Takes the first of these transactions not tied yet, live ones first.
        // Takes the first of these transactions not tied yet, live ones first. With $ownOnly, only a
        // live transaction whose line already carried the same reference text: between twins that
        // nothing else tells apart (same day, amount and label), each line first finds its own.
        $claim = function (array $ids, array $line, bool $ownOnly) use (&$claimed, $rank, $namedOtherwise, $carried, $known): ?string {
            $ids = array_map(strval(...), array_keys($ids));
            usort($ids, fn (string $a, string $b) => $rank[$a] <=> $rank[$b]);
            $text = $line['seen_reference'] ?? $line['reference'];
            foreach ($ids as $id) {
                $own = $text !== null && isset($carried[$id][$text]) && ! $known[$id]['deleted'];
                if (! isset($claimed[$id]) && ! $namedOtherwise($line, $id) && ($own || ! $ownOnly)) {
                    $claimed[$id] = true;

                    return $id;
                }
            }

            return null;
        };

        $passes = [
            [RowMatch::Certain, fn (array $line) => $line['reference'] === null ? [] : ($byReference[self::identity($line)] ?? [])],
            [RowMatch::Probable, fn (array $line) => $byBankPrint[self::print($line)] ?? []],
            [RowMatch::Probable, fn (array $line) => $byPrint[self::print($line)] ?? []],
        ];
        // Lines with a reference choose first, then by content: a line that may take fewer
        // transactions is served before one that may take any, whatever their order in the file.
        $inTurn = $lines;
        usort($inTurn, fn (array $a, array $b) => [$a['reference'] === null, (string) $a['reference'], self::print($a), $a['position']]
            <=> [$b['reference'] === null, (string) $b['reference'], self::print($b), $b['position']]);
        foreach ($passes as [$match, $candidates]) {
            // Two rounds: the lines that find their own transaction, then the others — so that no
            // line takes the twin another line is about to recognise, whatever the identifiers are.
            foreach ([true, false] as $ownOnly) {
                foreach ($inTurn as $line) {
                    if (isset($result[$line['position']])) {
                        continue;
                    }
                    $id = $claim($candidates($line), $line, $ownOnly);
                    if ($id !== null) {
                        $result[$line['position']] = [$known[$id]['deleted'] ? RowMatch::Deleted : $match, [$id]];
                    }
                }
            }
        }

        // Pass 4: what is left, by amount and nearby date. A removed transaction counts when it came
        // from a statement of the same days: the bank giving it again must not bring it back unasked.
        $open = [];
        foreach ($transactions as $transaction) {
            $id = $transaction['id'];
            $fromTheseDays = isset($tiedInPeriod[$id]);
            if (! isset($claimed[$id]) && ($fromTheseDays || (! $transaction['deleted'] && ! isset($tied[$id])))) {
                $open[$transaction['amount_cents']][] = $transaction;
            }
        }
        $near = $lineCount = $left = [];
        foreach ($lines as $line) {
            if (isset($result[$line['position']])) {
                continue;
            }
            $left[$line['position']] = $line;
            $near[$line['position']] = [];
            foreach ($open[$line['amount_cents']] ?? [] as $transaction) {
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
                count($ids) === 1 && $lineCount[$ids[0]] === 1 && ! $namedOtherwise($left[$position], $ids[0]) => [$known[$ids[0]]['deleted'] ? RowMatch::Deleted : RowMatch::Probable, $ids],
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

    /**
     * What makes a duplicate certain: the reference of the bank, confirmed by the day and the
     * amount. A reference alone is not enough: a column taken for one may repeat (a mandate, a
     * card number), and a different operation must never be dropped for it.
     *
     * @param  array{booked_on: string, amount_cents: int, reference: ?string, ...}  $operation
     */
    private static function identity(array $operation): string
    {
        return $operation['booked_on'].'|'.$operation['amount_cents'].'|'.$operation['reference'];
    }

    public static function daysBetween(string $a, string $b): int
    {
        // DateInterval counts whole days as an integer.
        return (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }
}
