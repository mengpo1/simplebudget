<?php

namespace Tests\Unit\Imports;

use App\Enums\RowMatch;
use App\Imports\Matcher;
use PHPUnit\Framework\TestCase;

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
}
