<?php

namespace Tests\Unit\Imports;

use App\Enums\RowMatch;
use App\Imports\Matcher;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The comparison of a statement with a register (docs/FINANCE.md R-15), on fixed identifiers:
 * what depends on the order of identifiers is decided here once and for all, where the tests on
 * the database draw them at random.
 */
class MatcherTest extends TestCase
{
    private const A = 'aaaaaaaa-0000-4000-8000-000000000000';

    private const B = 'bbbbbbbb-0000-4000-8000-000000000000';

    private const C = 'cccccccc-0000-4000-8000-000000000000';

    private const D = 'dddddddd-0000-4000-8000-000000000000';

    /**
     * A coffee of 1,20 on the 5th of February: every line and transaction of these tests is one.
     *
     * @return array{position: int, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference: ?string}
     */
    private static function line(int $position, ?string $identifier, ?string $text = null): array
    {
        return ['position' => $position, 'booked_on' => '2026-02-05', 'amount_cents' => -120, 'label' => 'CB CAFE DE LA GARE', 'reference' => $identifier, 'seen_reference' => $text ?? $identifier];
    }

    /**
     * @return array{id: string, booked_on: string, amount_cents: int, label: string, deleted: bool}
     */
    private static function coffee(string $id, bool $deleted = false): array
    {
        return ['id' => $id, 'booked_on' => '2026-02-05', 'amount_cents' => -120, 'label' => 'CB CAFE DE LA GARE', 'deleted' => $deleted];
    }

    /**
     * An earlier line of a statement tied to a transaction: with an identifier when its import had ones.
     *
     * @return array{transaction_id: string, booked_on: string, amount_cents: int, label: string, reference: ?string, seen_reference: ?string}
     */
    private static function earlier(string $transaction, ?string $identifier, ?string $text = null): array
    {
        return ['transaction_id' => $transaction, 'booked_on' => '2026-02-05', 'amount_cents' => -120, 'label' => 'CB CAFE DE LA GARE', 'reference' => $identifier, 'seen_reference' => $text ?? $identifier];
    }

    /**
     * @param  array<int, array{0: RowMatch, 1: list<string>}>  $result
     * @return array<int, array{0: string, 1: list<string>}>
     */
    private static function plain(array $result): array
    {
        return array_map(fn (array $answer) => [$answer[0]->value, $answer[1]], $result);
    }

    public function test_between_twins_a_line_finds_the_transaction_that_carried_its_text(): void
    {
        // Two twins, read from a statement whose references had no stated nature. The one that sorts
        // first by its identifier carried R2, the other R1.
        $transactions = [self::coffee(self::A), self::coffee(self::B)];
        $imported = [self::earlier(self::A, null, 'R2'), self::earlier(self::B, null, 'R1')];

        // Whatever the order of the lines, each finds its own transaction, not its twin.
        $expected = ['R1' => ['probable', [self::B]], 'R2' => ['probable', [self::A]]];
        foreach ([['R1', 'R2'], ['R2', 'R1']] as $order) {
            $answers = self::plain(Matcher::classify([self::line(1, null, $order[0]), self::line(2, null, $order[1])], $transactions, $imported));
            $this->assertSame($expected[$order[0]], $answers[1]);
            $this->assertSame($expected[$order[1]], $answers[2]);
        }
        // The same with identifiers, which the earlier lines did not have: found by content, each its own.
        $answers = self::plain(Matcher::classify([self::line(1, 'R1'), self::line(2, 'R2')], $transactions, $imported));
        $this->assertSame([1 => ['probable', [self::B]], 2 => ['probable', [self::A]]], $answers);
    }

    public function test_a_new_twin_does_not_take_the_transaction_of_the_known_one(): void
    {
        // One coffee is known, read as R2. The statement now holds two: R1 comes first in every order
        // the lines are served in, and must not take the transaction of R2.
        $answers = self::plain(Matcher::classify(
            [self::line(1, 'R1'), self::line(2, 'R2')],
            [self::coffee(self::A)],
            [self::earlier(self::A, null, 'R2')],
        ));

        $this->assertSame([1 => ['new', []], 2 => ['probable', [self::A]]], $answers);
    }

    public function test_a_live_twin_comes_before_a_removed_one_that_carried_the_text(): void
    {
        // The transaction that carried R1 was removed; its twin is alive. The text of a reference does
        // not tell a line that it was removed: the live transaction is proposed, as without any text.
        $answers = self::plain(Matcher::classify(
            [self::line(1, null, 'R1')],
            [self::coffee(self::A, deleted: true), self::coffee(self::B)],
            [self::earlier(self::A, null, 'R1'), self::earlier(self::B, null, 'R9')],
        ));
        $this->assertSame([1 => ['probable', [self::B]]], $answers);

        // Alone, the removed one is what the line was: not recreated unasked.
        $answers = self::plain(Matcher::classify([self::line(1, null, 'R1')], [self::coffee(self::A, deleted: true)], [self::earlier(self::A, null, 'R1')]));
        $this->assertSame([1 => ['deleted', [self::A]]], $answers);
    }

    public function test_a_text_carried_by_several_transactions_is_no_identifier_whoever_says_so(): void
    {
        // The same text on two transactions, from lines merely matched, read without any stated nature;
        // then on a third one, from a statement that called it an identifier.
        $transactions = [self::coffee(self::A), self::coffee(self::B), self::coffee(self::C)];
        $imported = [self::earlier(self::A, null, 'MANDAT'), self::earlier(self::B, null, 'MANDAT'), self::earlier(self::C, 'MANDAT')];

        // A line of the same day and amount under that "identifier": never a certain duplicate.
        $answers = self::plain(Matcher::classify([self::line(1, 'MANDAT')], $transactions, $imported));
        $this->assertSame('probable', $answers[1][0]);

        // Carried by one transaction only, it is one.
        $answers = self::plain(Matcher::classify([self::line(1, 'MANDAT')], [self::coffee(self::C)], [self::earlier(self::C, 'MANDAT')]));
        $this->assertSame([1 => ['certain', [self::C]]], $answers);
        // And a text without the nature of an identifier never makes anything certain, however unique.
        $answers = self::plain(Matcher::classify([self::line(1, null, 'MANDAT')], [self::coffee(self::C)], [self::earlier(self::C, null, 'MANDAT')]));
        $this->assertSame([1 => ['probable', [self::C]]], $answers);
    }

    /**
     * An operation of 1,20 in February: what a transaction holds, or a line of a statement — with its
     * reference, an identifier when $identifies — or an earlier line, tied to $transaction.
     *
     * @return array<string, mixed>
     */
    private static function op(string $label, int $day = 5, ?string $text = null, bool $identifies = false, ?string $transaction = null, bool $deleted = false): array
    {
        return [
            'booked_on' => sprintf('2026-02-%02d', $day), 'amount_cents' => -120, 'label' => $label, 'deleted' => $deleted,
            'reference' => $identifies ? $text : null, 'seen_reference' => $text, 'transaction_id' => $transaction,
        ];
    }

    /**
     * What classify() says of each line, by what the line holds (day, label, reference), the
     * transactions left to the user being named as the test names them — or only counted, where
     * some cannot be told apart. $names gives the identifiers, in their order, to the transactions;
     * $order is the order of the lines in the file.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $transactions  by name
     * @param  list<array<string, mixed>>  $imported  each naming its transaction
     * @param  list<string>  $names
     * @param  list<int>  $order
     * @return list<string>
     */
    private static function said(array $lines, array $transactions, array $imported, array $names, array $order, bool $named = true): array
    {
        $ids = array_combine($names, array_slice([self::A, self::B, self::C, self::D], 0, count($names)));
        $answers = Matcher::classify(
            array_map(fn (int $index, int $at) => ['position' => $at + 1] + $lines[$index], $order, array_keys($order)),
            array_map(fn (string $name) => ['id' => $ids[$name]] + $transactions[$name], $names),
            array_map(fn (array $earlier) => ['transaction_id' => $ids[$earlier['transaction_id']]] + $earlier, $imported),
        );
        $said = [];
        foreach ($order as $at => $index) {
            [$match, $found] = $answers[$at + 1];
            $found = array_map(fn (string $id) => array_search($id, $ids, true), $found);
            sort($found);
            $said[] = substr($lines[$index]['booked_on'], 8).' '.$lines[$index]['label'].' '.($lines[$index]['seen_reference'] ?? '-').': '.$match->value
                .($match === RowMatch::Ambiguous ? ' ['.($named ? implode(', ', $found) : count($found)).']' : '');
        }
        sort($said);

        return $said;
    }

    /**
     * The same under every order of the lines and every way of giving the identifiers to the
     * transactions: the answer must not change.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $transactions
     * @param  list<array<string, mixed>>  $imported
     * @return list<string>
     */
    private function whatever(array $lines, array $transactions, array $imported): array
    {
        $first = null;
        foreach (self::orders(array_keys($transactions)) as $names) {
            foreach (self::orders(array_keys($lines)) as $order) {
                $said = self::said($lines, $transactions, $imported, $names, $order);
                $first ??= $said;
                $this->assertSame($first, $said);
            }
        }

        return $first ?? [];
    }

    /**
     * @param  list<mixed>  $items
     * @return list<list<mixed>> every order of these
     */
    private static function orders(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }
        $orders = [];
        foreach ($items as $at => $item) {
            $rest = $items;
            unset($rest[$at]);
            foreach (self::orders(array_values($rest)) as $order) {
                $orders[] = [$item, ...$order];
            }
        }

        return $orders;
    }

    public function test_lines_that_differ_and_may_take_the_same_transaction_are_left_to_the_user(): void
    {
        // Found by replaying histories under other identifiers. Two coffees of the 10th and one
        // subscription of the 6th; a statement once tied the first coffee to a subscription line, so
        // that it stands under two contents. The statement now holds two coffees and two subscriptions:
        // four lines for three transactions, one of them is new — a coffee if the first coffee is one
        // of the subscriptions, a subscription otherwise. Nothing tells, and it used to depend on the
        // order of identifiers.
        $transactions = ['coffee' => self::op('CB CAFE', 10), 'twin' => self::op('CB CAFE', 10), 'subscription' => self::op('PRLV ABO', 6)];
        $imported = [
            self::op('CB CAFE', 10, 'ID2', transaction: 'coffee'), self::op('PRLV ABO', 6, 'ID4', transaction: 'coffee'),
            self::op('CB CAFE', 10, 'ID3', transaction: 'twin'),
            self::op('PRLV ABO', 6, 'ID1', transaction: 'subscription'), self::op('PRLV ABO', 6, 'ID4', transaction: 'subscription'),
        ];
        $lines = [self::op('PRLV ABO', 6, 'ID1'), self::op('CB CAFE', 10, 'ID2'), self::op('CB CAFE', 10, 'ID3'), self::op('PRLV ABO', 6, 'ID4')];

        $this->assertSame([
            '06 PRLV ABO ID1: ambiguous [coffee, subscription]', '06 PRLV ABO ID4: ambiguous [coffee, subscription]',
            '10 CB CAFE ID2: ambiguous [coffee, twin]', '10 CB CAFE ID3: ambiguous [coffee, twin]',
        ], $this->whatever($lines, $transactions, $imported));

        // Without the stray line of the 6th, nothing is shared: both coffees are found, and one of the
        // two subscription lines — they say the same — finds the only subscription.
        unset($imported[1]);
        $this->assertSame(
            ['06 PRLV ABO: new', '06 PRLV ABO: probable', '10 CB CAFE: probable', '10 CB CAFE: probable'],
            self::whateverTheReference($this->whatever($lines, $transactions, array_values($imported))),
        );
    }

    /**
     * The answers without the reference of each line: for lines of one content, which of them is
     * matched is not the point.
     *
     * @param  list<string>  $said
     * @return list<string>
     */
    private static function whateverTheReference(array $said): array
    {
        $said = array_map(fn (string $answer) => (string) preg_replace('/ \S+(: .*)$/', '$1', $answer), $said);
        sort($said);

        return $said;
    }

    public function test_between_transactions_alike_the_one_tied_first_is_taken_whatever_the_identifiers(): void
    {
        // Two coffees that the comparison cannot tell apart. Cancelling a statement does not treat alike
        // what it created and what it found, so which of them a later line takes must not be drawn, nor
        // follow from how a reference is spelt. In each case the line has no reference of its own, and
        // the answer is the same whichever of the two identifiers each coffee has.
        $taken = fn (callable $imported): array => array_map(
            fn (array $ids) => self::plain(Matcher::classify([self::line(1, null)], [self::coffee($ids[1]), self::coffee($ids[0])], $imported($ids[0], $ids[1])))[1],
            [[self::A, self::B], [self::B, self::A]],
        );

        // Created by one statement, and one of them found again since: the one statements agree on,
        // however the references are spelt.
        foreach ([['R1', 'R9'], ['R9', 'R1']] as [$ofMore, $ofLess]) {
            $this->assertSame(
                [['probable', [self::A]], ['probable', [self::B]]],
                $taken(fn (string $more, string $less) => [
                    ['statement' => 1, 'created' => true] + self::earlier($less, null, $ofLess),
                    ['statement' => 1, 'created' => true] + self::earlier($more, null, $ofMore),
                    ['statement' => 2] + self::earlier($more, null, $ofMore),
                ]),
            );
        }
        // Tied once each, by two statements: the coffee of the older one, however the references are spelt.
        $this->assertSame(
            [['probable', [self::A]], ['probable', [self::B]]],
            $taken(fn (string $old, string $new) => [self::earlier($old, null, 'R9'), self::earlier($new, null, 'R1')]),
        );
        // Tied by one statement, which found one and created the other: the one it found.
        foreach ([['R1', 'R9'], ['R9', 'R1']] as [$ofFound, $ofCreated]) {
            $this->assertSame(
                [['probable', [self::A]], ['probable', [self::B]]],
                $taken(fn (string $found, string $created) => [
                    ['statement' => 1, 'created' => true] + self::earlier($created, null, $ofCreated),
                    ['statement' => 1] + self::earlier($found, null, $ofFound),
                ]),
            );
        }
        // Tied the same way by one statement: by what it said of each, not by the order its lines came in.
        foreach ([false, true] as $reversed) {
            $this->assertSame(
                [['probable', [self::A]], ['probable', [self::B]]],
                $taken(function (string $one, string $other) use ($reversed) {
                    $rows = [['statement' => 1] + self::earlier($one, null, 'R1'), ['statement' => 1] + self::earlier($other, null, 'R9')];

                    return $reversed ? array_reverse($rows) : $rows;
                }),
            );
        }
        // And alike in all of that: the one its statement gave first.
        $this->assertSame(
            [['probable', [self::A]], ['probable', [self::B]]],
            $taken(fn (string $first, string $second) => [['statement' => 1] + self::earlier($first, null), ['statement' => 1] + self::earlier($second, null)]),
        );
    }

    public function test_what_the_later_passes_look_at_in_a_transaction_makes_two_transactions_differ(): void
    {
        // Entered by hand and never tied, or already tied by a statement of other days: a line left
        // over would find the first by its amount, not the second.
        $transactions = ['hand' => self::op('CB CAFE'), 'tied' => self::op('CB CAFE')];
        $this->assertSame(
            ['05 CB CAFE -: ambiguous [hand, tied]'],
            $this->whatever([self::op('CB CAFE')], $transactions, [self::op('CARTE CAFE', 2, transaction: 'tied')]),
        );
        $this->assertSame(['05 CB CAFE -: probable'], $this->whatever([self::op('CB CAFE')], $transactions, []));
        // Both tied, one by a statement of the day the new statement covers: that one alone would be
        // found again by its amount.
        $transactions = ['inside' => self::op('CB CAFE'), 'outside' => self::op('CB CAFE')];
        $imported = [self::op('CARTE CAFE', 5, transaction: 'inside'), self::op('CARTE CAFE', 2, transaction: 'outside')];
        $this->assertSame(['05 CB CAFE -: ambiguous [inside, outside]'], $this->whatever([self::op('CB CAFE')], $transactions, $imported));

        // Known under an identifier or not: it matters when a line of the statement has one, which
        // could then be matched with one and not with the other; it does not when none has.
        $transactions = ['named' => self::op('CB CAFE'), 'plain' => self::op('CB CAFE')];
        $imported = [self::op('CB CAFE', 5, 'F1', true, 'named'), self::op('CB CAFE', 5, transaction: 'plain')];
        // (The line that has one is two weeks away: too far to be either of them by its amount.)
        $this->assertSame(
            ['05 CB CAFE -: ambiguous [named, plain]', '20 VIR LOYER F9: new'],
            $this->whatever([self::op('CB CAFE'), self::op('VIR LOYER', 20, 'F9', true)], $transactions, $imported),
        );
        $this->assertSame(['05 CB CAFE -: probable'], $this->whatever([self::op('CB CAFE')], $transactions, $imported));
    }

    public function test_lines_of_one_content_that_differ_by_their_identifier_do_not_draw_for_a_transaction(): void
    {
        // A coffee entered by hand on the 5th; another, of the 6th, imported under an identifier. Two
        // lines of the 5th: one under that identifier, one under a new one. The line left over would
        // be matched with the coffee of the 6th or not, according to its identifier: the user decides.
        // The answer is the same whichever of the two names the coffee of the 6th was imported under.
        $transactions = ['hand' => self::op('CB CAFE', 5), 'bank' => self::op('CB CAFE', 6)];
        $lines = [self::op('CB CAFE', 5, 'A1', true), self::op('CB CAFE', 5, 'C3', true)];
        foreach (['A1', 'C3'] as $known) {
            $this->assertSame(
                ['05 CB CAFE A1: ambiguous [hand]', '05 CB CAFE C3: ambiguous [hand]'],
                $this->whatever($lines, $transactions, [self::op('CB CAFE', 6, $known, true, 'bank')]),
            );
        }
        // Two new identifiers are alike: one line is the coffee entered by hand, the other is new.
        $this->assertSame(
            ['05 CB CAFE: new', '05 CB CAFE: probable'],
            self::whateverTheReference($this->whatever($lines, $transactions, [self::op('CB CAFE', 6, 'Z9', true, 'bank')])),
        );
        // References are texts: "7" and "007" are two, in whatever order the lines come.
        $this->assertSame(
            ['05 CB CAFE: new', '05 CB CAFE: probable'],
            self::whateverTheReference($this->whatever([self::op('CB CAFE', 5, '7', true), self::op('CB CAFE', 5, '007', true)], ['hand' => self::op('CB CAFE', 5)], [])),
        );
    }

    public function test_a_line_does_not_choose_between_two_transactions_that_differ(): void
    {
        // Two coffees of the 5th came from one statement; the user then moved one to the 20th. A new
        // statement holds one coffee of the 5th and one of the 20th. If the first line took the moved
        // coffee, the second would find nothing and be created; if it took the other, both would be
        // matched. Identifiers used to decide: now the user does.
        $transactions = ['kept' => self::op('CB CAFE', 5), 'moved' => self::op('CB CAFE', 20)];
        $imported = [self::op('CB CAFE', 5, transaction: 'kept'), self::op('CB CAFE', 5, transaction: 'moved')];
        $this->assertSame(
            ['05 CB CAFE -: ambiguous [kept, moved]', '20 CB CAFE -: ambiguous [moved]'],
            $this->whatever([self::op('CB CAFE', 5), self::op('CB CAFE', 20)], $transactions, $imported),
        );
        // Two lines of the 5th take both, whichever takes which: nothing to choose.
        $this->assertSame(
            ['05 CB CAFE -: probable', '05 CB CAFE -: probable'],
            $this->whatever([self::op('CB CAFE', 5), self::op('CB CAFE', 5)], $transactions, $imported),
        );

        // Between two coffees that nothing tells apart, one line takes either: the same answer, and the
        // same register afterwards, whatever the identifiers.
        $transactions = ['one' => self::op('CB CAFE', 5), 'other' => self::op('CB CAFE', 5)];
        $imported = [self::op('CB CAFE', 5, transaction: 'one'), self::op('CB CAFE', 5, transaction: 'other')];
        $this->assertSame(['05 CB CAFE -: probable'], $this->whatever([self::op('CB CAFE', 5)], $transactions, $imported));
        // A live one is still taken before a removed one: that is a rule, not a draw.
        $transactions['other']['deleted'] = true;
        $this->assertSame(['05 CB CAFE -: probable'], $this->whatever([self::op('CB CAFE', 5)], $transactions, $imported));
        $this->assertSame(
            ['05 CB CAFE -: deleted', '05 CB CAFE -: probable'],
            $this->whatever([self::op('CB CAFE', 5), self::op('CB CAFE', 5)], $transactions, $imported),
        );
    }

    public function test_two_identifiers_of_one_transaction_in_one_statement_are_left_to_the_user(): void
    {
        // The user once said that the operations R1 and R2 were one transaction. A statement that
        // holds both says they are two: dropping one as a certain duplicate and creating the other
        // would be choosing between them.
        $transactions = ['one' => self::op('CB CAFE')];
        $imported = [self::op('CB CAFE', 5, 'R1', true, 'one'), self::op('CB CAFE', 5, 'R2', true, 'one')];
        $this->assertSame(
            ['05 CB CAFE R1: ambiguous [one]', '05 CB CAFE R2: ambiguous [one]'],
            $this->whatever([self::op('CB CAFE', 5, 'R1', true), self::op('CB CAFE', 5, 'R2', true)], $transactions, $imported),
        );
        // Alone, each is the certain duplicate it was.
        $this->assertSame(['05 CB CAFE R2: certain'], $this->whatever([self::op('CB CAFE', 5, 'R2', true)], $transactions, $imported));
    }

    public function test_a_transaction_left_to_the_user_is_not_taken_by_another_line(): void
    {
        // As above, the coffee of the 5th is left to the user by two lines. A third line of the same
        // amount, two days later and under another label, would have been matched with it by the amount.
        $transactions = ['one' => self::op('CB CAFE')];
        $imported = [self::op('CB CAFE', 5, 'R1', true, 'one'), self::op('CB CAFE', 5, 'R2', true, 'one')];
        $lines = [self::op('CB CAFE', 5, 'R1', true), self::op('CB CAFE', 5, 'R2', true), self::op('CARTE CAFE', 7)];
        $this->assertSame(
            ['05 CB CAFE R1: ambiguous [one]', '05 CB CAFE R2: ambiguous [one]', '07 CARTE CAFE -: ambiguous [one]'],
            $this->whatever($lines, $transactions, $imported),
        );
    }

    public function test_the_answer_never_depends_on_identifiers_nor_on_the_order_of_the_lines(): void
    {
        // Registers and statements drawn at random — the same ones at every run — where transactions
        // were renamed, moved, removed or tied under another content, with and without identifiers.
        $random = new Randomizer(new Mt19937(20261201));
        $pick = fn (array $among) => $among[$random->getInt(0, count($among) - 1)];
        $chance = fn (int $percent): bool => $random->getInt(1, 100) <= $percent;
        $contents = [['CB CAFE', 5], ['PRLV ABO', 6], ['CB CAFE', 9]];
        $text = fn (): ?string => $chance(25) ? null : $pick(['R1', 'R2', 'R3', 'R4']);
        $ambiguous = 0;
        for ($world = 0; $world < 600; $world++) {
            $transactions = $imported = $lines = [];
            foreach (array_slice(['t1', 't2', 't3', 't4'], 0, $random->getInt(0, 4)) as $name) {
                $bank = $pick($contents);
                $transactions[$name] = self::op(...($chance(15) ? $pick($contents) : $bank), deleted: $chance(15));
                for ($rows = $random->getInt(0, 2); $rows > 0; $rows--) {
                    $imported[] = self::op(...($chance(25) ? $pick($contents) : $bank), text: $text(), identifies: $chance(50), transaction: $name);
                }
            }
            $identifies = $chance(50);
            for ($count = $random->getInt(1, 4); $count > 0; $count--) {
                $lines[] = self::op(...$pick($contents), text: $text(), identifies: $identifies);
            }

            $first = null;
            for ($arrangement = 0; $arrangement < 8; $arrangement++) {
                $said = self::said($lines, $transactions, $imported, $random->shuffleArray(array_keys($transactions)), $random->shuffleArray(array_keys($lines)), named: false);
                $first ??= $said;
                $this->assertSame($first, $said, 'world '.$world);
            }
            $ambiguous += count(array_filter($first ?? [], fn (string $answer) => str_contains($answer, 'ambiguous')));
        }
        // The worlds do hold what the rule is about.
        $this->assertGreaterThan(50, $ambiguous);
    }
}
