<?php

namespace App\Loans;

use Carbon\CarbonImmutable;
use DomainException;

/**
 * The repayment schedule of a loan at a fixed rate, repaid by constant instalments — the only loan
 * worked out here. Whole numbers only: amounts are integer cents, a rate is a whole number of
 * thousandths of a percent a year (3,45 % = 3450), and nothing goes through a floating-point number.
 *
 * Conventions, the same wherever a schedule is worked out:
 * - the rate of one period is the nominal rate of the year divided by the number of instalments a
 *   year (proportional rate);
 * - the interest of a period is what is left to repay times that rate, rounded to the cent, half up;
 * - an instalment — principal and interest, insurance apart — is constant; its part of principal is
 *   the instalment less the interest of the period; the last instalment repays what is left, and so
 *   differs from the others: by a few cents to a few euros with the instalment worked out here, the
 *   more so the longer the loan (62 281,64 at 7,945 % over 360 months: 454,61, and a last instalment
 *   of 462,01), and without bound with an instalment that was typed in; a schedule stops once
 *   nothing is left;
 * - the instalment, when the lender's figure is not given, is the one, to the cent, that leaves the
 *   least to settle after the number of instalments asked for (payment());
 * - due dates are counted from the first one, by steps of 1, 3, 6 or 12 months; the first period
 *   is taken as a whole one.
 *
 * Not worked out: a variable or revisable rate, a deferred or interest-only loan, stepped or smoothed
 * instalments, insurance charged on what is left to repay, a first instalment raised by interim
 * interest. The schedule of the lender is then imported or entered, and followed as it is.
 *
 * What is worked out here is an estimate, never the schedule of the bank.
 */
final class Amortisation
{
    public const INSUFFICIENT = 'Échéance insuffisante : elle ne couvre pas les intérêts de la première période, le capital ne serait jamais remboursé.';

    /** A rate is counted in thousandths of a percent: 100 000 of them make 100 %. */
    private const RATE_UNIT = 100000;

    /**
     * The interest of one period on what is left to repay, rounded to the cent, half up.
     *
     * Whole numbers up to 100 000 000 000,00 left to repay at 100 % a year: twice their product is
     * 2 × 10^18, below what an integer holds.
     *
     * @param  int  $balance  cents left to repay, never negative
     * @param  int  $rate  thousandths of a percent a year
     * @param  int  $perYear  instalments a year: 12, 4, 2 or 1
     */
    public static function interest(int $balance, int $rate, int $perYear): int
    {
        $whole = self::RATE_UNIT * $perYear;

        return intdiv(2 * $balance * $rate + $whole, 2 * $whole);
    }

    /**
     * The constant instalment, when the lender's figure is not given: the one, to the cent, that
     * leaves the least to settle after $count payments. Found among whole numbers: the smallest
     * instalment that leaves nothing, then the cent below it if what that one leaves is smaller than
     * what the first overpays; when both are as far, the larger. At a rate of zero this is the
     * principal divided by the number of instalments, to the nearest cent.
     *
     * An instalment that does not exceed the interest of the first period repays nothing: none is
     * considered, and the search starts just above.
     */
    public static function payment(int $principal, int $rate, int $perYear, int $count): int
    {
        $interest = self::interest($principal, $rate, $perYear);
        // From the least that repays anything to what repays everything at once.
        [$low, $high] = [$interest + 1, $principal + $interest];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if (self::left($principal, $rate, $perYear, $middle, $count) <= 0) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }
        $below = $low - 1;
        if ($below > $interest && self::left($principal, $rate, $perYear, $below, $count) < -self::left($principal, $rate, $perYear, $low, $count)) {
            return $below;
        }

        return $low;
    }

    /**
     * The instalments that repay $balance: $count of them at most, the last of which repays what is
     * left; fewer when nothing is left before.
     *
     * @param  int  $payment  one instalment, principal and interest
     * @return list<array{principal: int, interest: int, balance: int}> for each instalment, its two parts and what is left to repay after it
     */
    public static function schedule(int $balance, int $rate, int $perYear, int $payment, int $count): array
    {
        if ($payment <= self::interest($balance, $rate, $perYear)) {
            throw new DomainException(self::INSUFFICIENT);
        }
        $instalments = [];
        for ($rank = 1; $rank <= $count && $balance > 0; $rank++) {
            $interest = self::interest($balance, $rate, $perYear);
            // What is left only gets smaller: the instalment exceeds the interest of every period after the first.
            $principal = $rank === $count ? $balance : min($payment - $interest, $balance);
            $balance -= $principal;
            $instalments[] = ['principal' => $principal, 'interest' => $interest, 'balance' => $balance];
        }

        return $instalments;
    }

    /**
     * The day an instalment is due: the first due date, then as many steps as its rank, counted
     * from that first date and never from the one before — due on the 31st, an instalment falls on
     * the last day of a shorter month and comes back to the 31st.
     *
     * @param  int  $rank  0 for the first instalment
     */
    public static function dueOn(CarbonImmutable $first, int $perYear, int $rank): CarbonImmutable
    {
        return $first->addMonthsNoOverflow($rank * intdiv(12, $perYear));
    }

    /**
     * What is left to settle after $count payments of an instalment that exceeds the interest of the
     * first period: more than zero when it repays too little, less when it repays too much — then
     * counted as if every payment were still made in full. The larger the instalment, the smaller.
     */
    private static function left(int $balance, int $rate, int $perYear, int $payment, int $count): int
    {
        for ($paid = 0; $paid < $count && $balance > 0; $paid++) {
            $balance += self::interest($balance, $rate, $perYear) - $payment;
        }

        return $balance - ($count - $paid) * $payment;
    }
}
