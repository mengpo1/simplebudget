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
 * min(k, m) of them, and the others go on. A transaction is tied to one line at most.
 *
 * What is created, matched or left out by default depends on what the file and the register
 * hold — never on the order of the lines, nor on the identifiers of the transactions, which are
 * random. In passes 1 to 3, where taking one transaction rather than another would change that
 * answer and nothing settles it, the lines are ambiguous: the user decides.
 */
final class Matcher
{
    /** A manual entry is rarely dated like the bank dates the operation: same window as Actual Budget. */
    public const DAYS = 7;

    /**
     * @param  list<array{position: int, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference?: ?string}>  $lines  the valid lines of the statement; "reference" when it identifies the operation, "seen_reference" its text whatever its nature
     * @param  list<array{id: string, booked_on: string, amount_cents: int, label: string, deleted: bool}>  $transactions  the ordinary transactions of the account, removed ones included
     * @param  list<array{transaction_id: string, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference?: ?string, statement?: int, created?: bool}>  $imported  the lines of earlier confirmed imports, in the order they were imported, with the transaction each was tied to; "reference" when it identified the operation, "seen_reference" whatever its nature (only to know that a reference repeats); "statement" the rank of its statement, older ones first (each line its own when absent), "created" when the line created its transaction
     * @param  list<string>  $repeating  references that an import saw on several transactions when it was confirmed: cancelled since, its lines no longer count, what it proved does
     * @return array<int, array{0: RowMatch, 1: list<string>}> by position: the classification and the transactions it rests on
     */
    public static function classify(array $lines, array $transactions, array $imported, array $repeating = []): array
    {
        if ($lines === []) {
            return [];
        }
        usort($lines, fn (array $a, array $b) => $a['position'] <=> $b['position']);
        // The days the statement covers: an operation imported earlier and dated within them should be in it.
        $first = min(array_column($lines, 'booked_on'));
        $last = max(array_column($lines, 'booked_on'));

        // A reference names one operation. One that comes back on several lines of the statement, or
        // that earlier statements gave to several transactions, is something else (a card number, a
        // mandate): it proves nothing, and the lines that carry it are compared as if they had none.
        $uses = $owners = $carried = $past = $origin = [];
        foreach ($lines as $line) {
            if ($line['reference'] !== null) {
                $uses[$line['reference']] = ($uses[$line['reference']] ?? 0) + 1;
            }
        }
        foreach (array_values($imported) as $at => $earlier) {
            // Counted whatever the nature stated when that line was imported: a text that several
            // transactions carry repeats, even if nobody had called it an identifier yet.
            $seen = $earlier['seen_reference'] ?? $earlier['reference'];
            if ($seen !== null) {
                $owners[$seen][$earlier['transaction_id']] = true;
                $carried[$earlier['transaction_id']][$seen] = true;
            }
            $past[$earlier['transaction_id']][] = self::print($earlier).'|'.$earlier['reference'].'|'.$seen;
            // The statement that tied it first, whether it had found it or created it, and that line.
            $origin[$earlier['transaction_id']] ??= [$earlier['statement'] ?? $at, $earlier['created'] ?? false, $at];
        }

        // Transactions are taken live ones first; then the one most statements tied — a line seen
        // again is the operation the statements already agree on; then the one a statement tied
        // first — the oldest statement and, of one statement, what it had found before what it
        // created. Cancelling a statement then removes what it would have removed had no later one
        // come, in the cases this order can settle. Only then by what the statements said of them.
        // The order of identifiers, which is random, only ever decides between transactions that
        // no statement tied and that nothing tells apart.
        $order = [];
        foreach ($transactions as $transaction) {
            [$statement, $created, $at] = $origin[$transaction['id']] ?? [PHP_INT_MAX, false, 0];
            $rows = $past[$transaction['id']] ?? [];
            $face = self::print($transaction).'#'.implode('#', $rows);
            $order[$transaction['id']] = [$transaction['deleted'], -count($rows), $statement, $created, $face, $at, $transaction['id']];
        }
        unset($past);
        usort($transactions, fn (array $a, array $b) => $order[$a['id']] <=> $order[$b['id']]);
        $known = array_column($transactions, null, 'id');
        $rank = array_flip(array_column($transactions, 'id'));
        $repeating = array_flip($repeating);
        $reliable = fn (?string $reference): bool => $reference !== null && ! isset($repeating[$reference])
            && ($uses[$reference] ?? 0) <= 1 && count($owners[$reference] ?? []) <= 1;
        foreach ($lines as $index => $line) {
            if (! $reliable($line['reference'])) {
                $lines[$index]['reference'] = null;
            }
        }

        $byReference = $byBankPrint = $byPrint = $references = $named = $tied = $tiedInPeriod = [];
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
                $named[$earlier['reference']] = true;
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

        // What the passes look at in a transaction, its identifier apart: two transactions alike in
        // all of it stand for one another, and which of them a line takes changes nothing. (Its
        // references are looked at only for a line that has one.)
        $kind = function (string $id) use ($known, $tied, $tiedInPeriod, $references, $uses): string {
            $given = $uses === [] ? [] : array_map(strval(...), array_keys($references[$id] ?? []));
            sort($given, SORT_STRING);

            return self::print($known[$id]).'|'.isset($tied[$id]).'|'.isset($tiedInPeriod[$id]).'|'.json_encode($given);
        };
        // The same of a line among lines of one content: what the later passes look at is its
        // reference — none, one that no transaction is known under, or one that a transaction is.
        $lineKind = fn (array $line): string => match (true) {
            $line['reference'] === null => 'none',
            isset($named[$line['reference']]) => 'known '.$line['reference'],
            default => 'new',
        };

        $result = $claimed = $contested = [];
        $passes = [
            [RowMatch::Certain, fn (array $line) => $line['reference'] === null ? null : self::identity($line), $byReference],
            [RowMatch::Probable, self::print(...), $byBankPrint],
            [RowMatch::Probable, self::print(...), $byPrint],
        ];
        // Lines with a reference choose first, then by content: their order in the file only ever
        // decides between lines that say the same.
        // (References are compared as text: "7" and "007" are two.)
        $turn = fn (array $line): array => [$line['reference'] === null, '#'.$line['reference'], self::print($line), '#'.($line['seen_reference'] ?? ''), $line['position']];
        $inTurn = $lines;
        usort($inTurn, fn (array $a, array $b) => $turn($a) <=> $turn($b));
        foreach ($passes as [$match, $key, $index]) {
            // The lines left, grouped by what this pass looks them up with, each with the transactions
            // it may still take (live ones first), and who wants each transaction.
            $groups = $unclaimed = $wanted = [];
            foreach ($inTurn as $line) {
                if (isset($result[$line['position']]) || ($sought = $key($line)) === null) {
                    continue;
                }
                if (! isset($unclaimed[$sought])) {
                    $ids = array_filter(array_map(strval(...), array_keys($index[$sought] ?? [])), fn (string $id) => ! isset($claimed[$id]));
                    usort($ids, fn (string $a, string $b) => $rank[$a] <=> $rank[$b]);
                    $unclaimed[$sought] = $ids;
                }
                $free = $line['reference'] === null ? $unclaimed[$sought]
                    : array_values(array_filter($unclaimed[$sought], fn (string $id) => ! $namedOtherwise($line, $id)));
                if ($free !== []) {
                    $groups[$sought][] = [$line, $free];
                    foreach ($free as $id) {
                        $wanted[$id][$sought] = true;
                    }
                }
            }
            foreach ($groups as $sought => $members) {
                $all = array_values(array_filter($unclaimed[$sought], fn (string $id) => isset($wanted[$id][$sought])));
                $live = array_values(array_filter($all, fn (string $id) => ! $known[$id]['deleted']));
                // The transactions of which the lines would take some and leave others: live ones are taken first.
                $split = match (true) {
                    count($members) < count($live) => $live,
                    count($members) > count($live) && count($members) < count($all) => array_values(array_diff($all, $live)),
                    default => [],
                };
                // The answer is sure when nobody else may take these transactions, every line of the
                // group may take any of them, and what is left behind — transactions, or lines when
                // there are more lines — is like what is taken. Otherwise which line gets which
                // transaction would decide what is created, matched or skipped, and nothing in the
                // data settles it: the user decides (docs/FINANCE.md R-15).
                $sure = count(array_unique(array_map($kind, $split))) <= 1
                    && (count($members) <= count($all) || count(array_unique(array_map(fn (array $member) => $lineKind($member[0]), $members))) === 1);
                foreach ($all as $id) {
                    $sure = $sure && ! isset($contested[$id]) && count($wanted[$id]) === 1;
                }
                foreach ($members as [, $free]) {
                    $sure = $sure && count($free) === count($all);   // a part of them otherwise
                }
                if (! $sure) {
                    foreach ($members as [$line, $free]) {
                        $result[$line['position']] = [RowMatch::Ambiguous, $free];
                    }
                    $contested += array_fill_keys($all, true);

                    continue;
                }
                // Two rounds: the lines that find the live transaction that already carried their
                // reference text, then the others — between twins, each line first finds its own.
                foreach ([true, false] as $ownOnly) {
                    foreach ($members as [$line]) {
                        if (isset($result[$line['position']])) {
                            continue;
                        }
                        $text = $line['seen_reference'] ?? $line['reference'];
                        foreach ($all as $id) {
                            $own = $text !== null && isset($carried[$id][$text]) && ! $known[$id]['deleted'];
                            if (! isset($claimed[$id]) && ($own || ! $ownOnly)) {
                                $claimed[$id] = true;
                                $result[$line['position']] = [$known[$id]['deleted'] ? RowMatch::Deleted : $match, [$id]];
                                break;
                            }
                        }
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
        // A transaction left to the user by a line above is already wanted once: no line takes it unasked.
        $lineCount = array_map(fn () => 1, $contested);
        $near = $left = [];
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
            asort($candidates);   // nearest date first, then in the order of the transactions above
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
