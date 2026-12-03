<?php

namespace Tests\Unit\Households;

use App\Households\Split;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The parts of a split (AD-024, D3; INV-11): whole cents, the largest remainders first, the member
 * of the smallest identifier first between equal remainders, the sign of the amount given back to
 * each part — and parts that always add up to the amount.
 *
 * No application runs here. Every expected part was worked out by hand, apart from the code under
 * test: the exact part is amount × share / 10 000, a share being a number of hundredths of a
 * percent; each member gets the whole cents of it, and the cents left go to the largest remainders.
 * Members are named by made-up identifiers.
 */
class SplitTest extends TestCase
{
    /**
     * An amount in cents, the shares by member, and the parts worked out by hand.
     *
     * @return array<string, array{int, array<int, int>, array<int, int>}>
     */
    public static function worked(): array
    {
        return [
            // 0,5 cent each: nothing whole, one cent left, two equal remainders — the smallest identifier takes it.
            '0,01 at 50/50' => [1, [1 => 5000, 2 => 5000], [1 => 1, 2 => 0]],
            // 1 250,5 cents each: 1 250 each, one cent left, equal remainders.
            '25,01 at 50/50' => [2501, [1 => 5000, 2 => 5000], [1 => 1251, 2 => 1250]],
            // 740,4 and 493,6: 740 and 493, one cent left, to the remainder of 0,6.
            '12,34 at 60/40' => [1234, [1 => 6000, 2 => 4000], [1 => 740, 2 => 494]],
            // 3 334, 3 333 and 3 333 exactly: nothing left.
            '100,00 at 33,34/33,33/33,33' => [10000, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 3334, 2 => 3333, 3 => 3333]],
            // 3 334,3334, 3 333,3333 and 3 333,3333: one cent left, to the remainder of 3 334 ten-thousandths.
            '100,01 at 33,34/33,33/33,33' => [10001, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 3335, 2 => 3333, 3 => 3333]],
            // 0,6666, 0,6666 and 0,6668: two cents left — one to the third, then, between equal remainders, to the first.
            '0,02 at 33,33/33,33/33,34' => [2, [1 => 3333, 2 => 3333, 3 => 3334], [1 => 1, 2 => 0, 3 => 1]],
            // 0,3334, 0,3333 and 0,3333: the cent goes to the first.
            '0,01 between three' => [1, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 1, 2 => 0, 3 => 0]],
            // 0,6668, 0,6666 and 0,6666: one cent to the first, the other to the second, before the third.
            '0,02 between three' => [2, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 1, 2 => 1, 3 => 0]],
            // A member who has nothing gets nothing, were their identifier the smallest.
            '0,01 with a member at 0 %' => [1, [1 => 0, 2 => 5000, 3 => 5000], [1 => 0, 2 => 1, 3 => 0]],
            '0,01 at 0/100' => [1, [1 => 0, 2 => 10000], [1 => 0, 2 => 1]],
            '12,34 at 100/0' => [1234, [1 => 10000, 2 => 0], [1 => 1234, 2 => 0]],
            // Prime amounts. 97 × 0,6 = 58,2 and 97 × 0,4 = 38,8: the cent left goes to the second.
            '0,97 at 60/40' => [97, [1 => 6000, 2 => 4000], [1 => 58, 2 => 39]],
            // 101 × 0,7 = 70,7; × 0,2 = 20,2; × 0,1 = 10,1: the cent left goes to the first.
            '1,01 at 70/20/10' => [101, [1 => 7000, 2 => 2000, 3 => 1000], [1 => 71, 2 => 20, 3 => 10]],
            // 7 919 × 0,3334 = 2 640,1946; 7 919 × 0,3333 = 2 639,4027, twice: 7 918 whole cents, and the cent
            // left goes to the largest remainder — 4 027, twice: the second member, before the third.
            '79,19 at 33,34/33,33/33,33' => [7919, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 2640, 2 => 2640, 3 => 2639]],
            // 10 007 × 0,125 = 1 250,875 and 10 007 × 0,875 = 8 756,125: the cent left goes to the first.
            '100,07 at 12,5/87,5' => [10007, [1 => 1250, 2 => 8750], [1 => 1251, 2 => 8756]],
            // The largest amount that is entered, 100 000 000 000,00: exact thirds of a hundredth, nothing left.
            '10^13 cents between three' => [10_000_000_000_000, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 3_334_000_000_000, 2 => 3_333_000_000_000, 3 => 3_333_000_000_000]],
            // One cent more: 0,3334, 0,3333 and 0,3333 of a cent are left over — to the first.
            '10^13 cents and one between three' => [10_000_000_000_001, [1 => 3334, 2 => 3333, 3 => 3333], [1 => 3_334_000_000_001, 2 => 3_333_000_000_000, 3 => 3_333_000_000_000]],
            // The largest whole number there is, 2^63 − 1, is odd: half of it and half a cent each.
            'the largest integer at 50/50' => [PHP_INT_MAX, [1 => 5000, 2 => 5000], [1 => 4_611_686_018_427_387_904, 2 => 4_611_686_018_427_387_903]],
            'nothing' => [0, [1 => 6000, 2 => 4000], [1 => 0, 2 => 0]],
        ];
    }

    /**
     * @param  array<int, int>  $shares
     * @param  array<int, int>  $parts
     */
    #[DataProvider('worked')]
    public function test_an_amount_is_split_to_the_cent(int $cents, array $shares, array $parts): void
    {
        // An amount received — a refund — gives positive parts.
        $this->assertSame($parts, Split::parts($cents, $shares));
        $this->assertSame($cents, array_sum(Split::parts($cents, $shares)));

        // The same amount spent gives the same parts, negative: the sign of the amount is given back to each part.
        $spent = array_map(fn (int $part) => -$part, $parts);
        $this->assertSame($spent, Split::parts(-$cents, $shares));
        $this->assertSame(-$cents, array_sum(Split::parts(-$cents, $shares)));
    }

    public function test_a_refund_lowers_the_part_of_each_member(): void
    {
        // 12,34 spent at 60/40, of which 2,01 is refunded: 201 × 0,6 = 120,6 and 201 × 0,4 = 80,4 — 121 and 80.
        $expense = Split::parts(-1234, [1 => 6000, 2 => 4000]);
        $refund = Split::parts(201, [1 => 6000, 2 => 4000]);

        $this->assertSame([1 => -740, 2 => -494], $expense);
        $this->assertSame([1 => 121, 2 => 80], $refund);
        $this->assertSame([-619, -414], [$expense[1] + $refund[1], $expense[2] + $refund[2]]);
        $this->assertSame(-1234 + 201, -619 - 414);
    }

    public function test_equal_remainders_are_settled_by_the_identifier_whatever_the_order_given(): void
    {
        // One cent at 50/50: the member 3 takes it, however the shares are written.
        $this->assertSame([3 => 1, 7 => 0], Split::parts(1, [3 => 5000, 7 => 5000]));
        $this->assertSame([3 => 1, 7 => 0], Split::parts(1, [7 => 5000, 3 => 5000]));

        // Between four members at 25 %, two cents leave four equal remainders: the two smallest identifiers take them, in every order.
        $shares = [9 => 2500, 2 => 2500, 5 => 2500, 4 => 2500];
        foreach ([[9, 2, 5, 4], [4, 5, 2, 9], [5, 9, 4, 2], [2, 4, 5, 9]] as $order) {
            $given = [];
            foreach ($order as $member) {
                $given[$member] = $shares[$member];
            }
            // 2 × 0,25 = 0,5 cent each: nothing whole, two cents left, four equal remainders.
            $this->assertSame([2 => 1, 4 => 1, 5 => 0, 9 => 0], Split::parts(2, $given), implode(', ', $order));
            // 3 cents: 0,75 each, three cents left — the three smallest identifiers.
            $this->assertSame([2 => -1, 4 => -1, 5 => -1, 9 => 0], Split::parts(-3, $given), implode(', ', $order));
        }
    }

    public function test_the_parts_always_add_up_to_the_amount(): void
    {
        $keys = [
            [1 => 5000, 2 => 5000],
            [1 => 6000, 2 => 4000],
            [1 => 10000, 2 => 0],
            [1 => 3334, 2 => 3333, 3 => 3333],
            [1 => 3333, 2 => 3333, 3 => 3334],
            [1 => 1, 2 => 9999],
            [1 => 2500, 2 => 2500, 3 => 2500, 4 => 2500],
            [1 => 1429, 2 => 1429, 3 => 1429, 4 => 1429, 5 => 1428, 6 => 1428, 7 => 1428],
            [1 => 9, 2 => 91, 3 => 900, 4 => 9000],
        ];
        $amounts = [...range(-1500, 1500), 9999, 10000, 10001, 123457, -123457, 99999989, 10_000_000_000_000, -10_000_000_000_000, 9_999_999_999_999];

        foreach ($keys as $shares) {
            foreach ($amounts as $cents) {
                $parts = Split::parts($cents, $shares);
                $this->assertSame($cents, array_sum($parts));
                $this->assertSame(array_keys($shares), array_keys($parts));
                foreach ($parts as $member => $part) {
                    // Each part is the exact part, to less than a cent — and never of the other sign.
                    $this->assertLessThan(10000, abs($part * 10000 - $cents * $shares[$member]));
                    $this->assertTrue($cents >= 0 ? $part >= 0 : $part <= 0);
                }
            }
        }
    }

    public function test_what_is_no_key_is_refused(): void
    {
        $members = [1, 2];
        $refused = [
            'a sum of 99,99 %' => [1 => 5000, 2 => 4999],
            'a sum of 100,01 %' => [1 => 5000, 2 => 5001],
            'a negative share' => [1 => -1, 2 => 10001],
            'a share above 100 %' => [1 => 10001, 2 => -1],
            'nothing shared out' => [1 => 0, 2 => 0],
            'a member left out' => [1 => 10000],
            'a person who is no member' => [1 => 5000, 2 => 2500, 3 => 2500],
            'a person in place of a member' => [1 => 5000, 3 => 5000],
            'nobody' => [],
        ];
        foreach ($refused as $what => $shares) {
            try {
                Split::check($shares, $members);
                $this->fail("Accepted: {$what}.");
            } catch (DomainException $refusal) {
                $this->assertNotSame('', $refusal->getMessage());
            }
        }
        // Whoever is named beside the members, the answer is the same: it tells nothing about that person.
        $answers = [];
        foreach ([[1 => 5000, 2 => 2500, 3 => 2500], [1 => 5000, 2 => 2500, 999999 => 2500], [1 => 10000]] as $shares) {
            try {
                Split::check($shares, $members);
            } catch (DomainException $refusal) {
                $answers[] = $refusal->getMessage();
            }
        }
        $this->assertCount(3, $answers);
        $this->assertCount(1, array_unique($answers));

        // And no amount is ever split by shares that are no whole.
        foreach ([[1 => 5000, 2 => 4999], [1 => 5000, 2 => 5001], [1 => -1, 2 => 10001], []] as $shares) {
            try {
                Split::parts(1000, $shares);
                $this->fail('Split by shares that are no whole: '.json_encode($shares));
            } catch (DomainException $refusal) {
                $this->assertNotSame('', $refusal->getMessage());
            }
        }

        Split::check([2 => 0, 1 => 10000], $members);   // a member may have nothing, and the order does not matter
        $this->assertSame([1 => 1000, 2 => 0], Split::parts(1000, [2 => 0, 1 => 10000]));
    }

    public function test_the_shares_proposed_are_equal_and_make_a_whole(): void
    {
        $this->assertSame([4 => 10000], Split::equal([4]));
        $this->assertSame([4 => 5000, 8 => 5000], Split::equal([8, 4]));
        // 10 000 / 3 = 3 333 and one hundredth left, to the smallest identifier.
        $this->assertSame([2 => 3334, 5 => 3333, 9 => 3333], Split::equal([9, 2, 5]));
        // 10 000 / 7 = 1 428 and four hundredths left, to the four smallest identifiers.
        $this->assertSame([1 => 1429, 2 => 1429, 3 => 1429, 4 => 1429, 5 => 1428, 6 => 1428, 7 => 1428], Split::equal([7, 6, 5, 4, 3, 2, 1]));
        $this->assertSame([], Split::equal([]));
        foreach (range(1, 12) as $count) {
            $this->assertSame(10000, array_sum(Split::equal(range(1, $count))));
        }
    }

    public function test_a_share_is_written_as_a_percentage(): void
    {
        $this->assertSame("33,34\u{00A0}%", Split::percent(3334));
        $this->assertSame("100,00\u{00A0}%", Split::percent(10000));
        $this->assertSame("0,05\u{00A0}%", Split::percent(5));
        $this->assertSame("0,00\u{00A0}%", Split::percent(0));
        $this->assertSame('12,50', Split::plain(1250));
    }
}
