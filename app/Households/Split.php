<?php

namespace App\Households;

use DomainException;

/**
 * The arithmetic of a split (AD-024, D3; INV-11): an amount in integer cents, shared between the
 * members a key lists. Whole numbers only, no state, nothing read and nothing written.
 *
 * A share is a whole number of hundredths of a percent, from 0 to 10 000; a key shares out exactly
 * 10 000. The exact part of a member is |amount| × share / 10 000: each gets its whole part, then
 * the cents left go one by one to the largest remainders — and, between equal remainders, to the
 * member of the smallest identifier first: a fixed order, whatever the order the shares are given
 * or read in. Each part then takes the sign of the amount: a refund gives positive parts, which
 * lower what each member spent. The parts always add up to the amount.
 */
final class Split
{
    /** 100 %, in hundredths of a percent. */
    public const WHOLE = 10_000;

    /**
     * The part of each member in an amount.
     *
     * @param  int  $cents  the amount, signed as in the register
     * @param  array<int, int>  $shares  hundredths of a percent by identifier of member, 10 000 in all
     * @return array<int, int> cents by identifier of member, in the order of the identifiers; their sum is the amount
     */
    public static function parts(int $cents, array $shares): array
    {
        self::whole($shares);
        ksort($shares);

        // |amount| × share is never formed: the amount is taken as so many times 10 000 and what is left,
        // so that no product leaves the range of integers, however large the amount.
        $magnitude = abs($cents);
        [$times, $rest] = [intdiv($magnitude, self::WHOLE), $magnitude % self::WHOLE];
        $parts = $remainders = [];
        foreach ($shares as $member => $share) {
            $parts[$member] = $times * $share + intdiv($rest * $share, self::WHOLE);
            $remainders[$member] = ($rest * $share) % self::WHOLE;
        }

        // The cents left: fewer than there are members with a remainder. Largest remainder first, then smallest identifier.
        $order = array_keys($shares);
        usort($order, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);
        foreach (array_slice($order, 0, $magnitude - array_sum($parts)) as $member) {
            $parts[$member]++;
        }

        return $cents < 0 ? array_map(fn (int $part) => -$part, $parts) : $parts;
    }

    /**
     * Refuses what is no key of these members: it lists each of them, and nobody else — a member
     * may have nothing —, each share is within a whole, and they add up to exactly a whole.
     *
     * @param  array<int, int>  $shares  hundredths of a percent by identifier of member
     * @param  list<int>  $members  the identifiers of the members of the household
     */
    public static function check(array $shares, array $members): void
    {
        $listed = array_keys($shares);
        sort($listed);
        sort($members);
        if ($listed !== $members) {
            // The same refusal whoever is named beside the members: a person of another household, or nobody.
            throw new DomainException('Une répartition liste tous les membres actuels du foyer, et eux seuls.');
        }
        self::whole($shares);
    }

    /**
     * The equal shares a form starts from: a whole shared out between the members, what is left of
     * it going to the smallest identifiers first. A proposal only: nothing is ever split by it
     * until a member says so.
     *
     * @param  list<int>  $members
     * @return array<int, int> hundredths of a percent by identifier of member
     */
    public static function equal(array $members): array
    {
        sort($members);
        $shares = [];
        foreach ($members as $at => $member) {
            $shares[$member] = intdiv(self::WHOLE, count($members)) + ($at < self::WHOLE % count($members) ? 1 : 0);
        }

        return $shares;
    }

    /**
     * 3334 → "33,34 %".
     */
    public static function percent(int $share): string
    {
        return self::plain($share)."\u{00A0}%";
    }

    /**
     * 3334 → "33,34": a share as it is typed back into a field.
     */
    public static function plain(int $share): string
    {
        return ($share < 0 ? '-' : '').intdiv(abs($share), 100).','.str_pad((string) (abs($share) % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<int, int>  $shares
     */
    private static function whole(array $shares): void
    {
        foreach ($shares as $share) {
            if ($share < 0 || $share > self::WHOLE) {
                throw new DomainException('Chaque part va de 0 à 100 %.');
            }
        }
        if (array_sum($shares) !== self::WHOLE) {
            throw new DomainException('Les parts doivent totaliser exactement 100 % : elles totalisent '.self::percent(array_sum($shares)).'.');
        }
    }
}
