<?php

namespace Tests\Feature\Loans;

use App\Loans\Amortisation;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The schedule of a loan (REQ-20, AD-022): worked out when the loan is entered, never worked out
 * again without being asked for, corrected by hand, recalculated from one instalment on, shortened
 * by an early repayment — and nothing of it ever written in the register.
 *
 * Every expected amount was worked out apart from the code under test, with exact fractions (see
 * LoanCase); the sums are written out in the comments.
 */
class LoanScheduleTest extends LoanCase
{
    public function test_a_loan_is_entered_and_its_schedule_worked_out_at_once(): void
    {
        $register = $this->register();
        $loan = $this->loan();

        // The instalment worked out — 856,07 —, and the twelve instalments of the reference, a month apart.
        $this->assertSame([85607, false, 12, 'Prêt auto', 'Banque Exemple', $this->courant->id], [$loan->payment_cents, $loan->payment_given, $loan->instalments, $loan->name, $loan->lender, $loan->account_id]);
        $this->assertSame($this->reference(), $this->schedule($loan));
        $this->assertSame(['crédit créé — Alice Martin', 'échéancier calculé : 12 échéance(s) — Alice Martin'], $this->history($loan));
        // Nothing is paid, nothing is deemed paid: five instalments are due and wait, seven are to come.
        $this->assertSame(array_fill(1, 5, 'unmatched') + array_fill(6, 7, 'planned'), $this->states($loan));
        // A loan writes no line, now or ever.
        $this->assertSame($register, $this->register());

        // With an insurance of 12,50 for each instalment, and arrangement fees of 150,00 that are no part of the schedule.
        $insured = $this->loan(null, ['name' => 'Prêt assuré', 'insurance_cents' => 1250, 'fees_cents' => 15000]);
        $this->assertSame($this->reference(insurance: 1250), $this->schedule($insured));
        $this->assertSame(85607 + 1250, $this->instalment($insured, 1)->total());
        $planned = $this->figures($insured)['planned'];
        // Planned cost: 272,89 of interest + 12 × 12,50 of insurance = 422,89, and 572,89 with the arrangement fees.
        $this->assertSame([12, 1000000, 27289, 15000, 0, 42289, 1042289, 57289], [$planned['count'], $planned['principal'], $planned['interest'], $planned['insurance'], $planned['fees'], $planned['cost'], $planned['total'], $planned['cost_with_fees']]);
        $this->assertSame($register, $this->register());
    }

    public function test_the_instalment_of_the_lender_is_followed_when_it_is_given(): void
    {
        // The lender says 860,00 a month: 818,33 of principal then 821,74…, and a last instalment of 811,80 (808,43 + 3,37).
        $loan = $this->loan(null, ['payment_cents' => 86000]);
        $this->assertSame([86000, true], [$loan->payment_cents, $loan->payment_given]);
        $schedule = $this->schedule($loan);
        $this->assertSame([['2026-02-05', 81833, 4167, 0, 0, 918167, 'computed'], ['2026-03-05', 82174, 3826, 0, 0, 835993, 'computed'], ['2027-01-05', 80843, 337, 0, 0, 0, 'computed']], [$schedule[1], $schedule[2], $schedule[12]]);
        $this->assertSame([1000000, 27180], [array_sum(array_column($schedule, 1)), array_sum(array_column($schedule, 2))]);

        // 41,67 does not cover the interest of the first month: refused, and nothing is entered.
        $this->assertSame(Amortisation::INSUFFICIENT, $this->refusal(fn () => $this->loan(null, ['payment_cents' => 4167])));
        $this->assertSame([1, 12], [DB::table('loans')->count(), DB::table('loan_instalments')->count()]);
    }

    public function test_several_loans_run_at_once_each_with_its_own_schedule(): void
    {
        $auto = $this->loan();
        // 15 000,00 at 3,45 % over 60 months: 272,54 a month, 229,41 + 43,13 then 230,07 + 42,47; 12 203,08 left after a year.
        $works = $this->loan(null, ['name' => 'Prêt travaux', 'principal_cents' => 1500000, 'rate_milli_percent' => 3450, 'instalments' => 60, 'first_due_on' => '2026-01-20']);
        // 12 000,00 at 4 % over 8 quarters, on the joint account: 1 568,28 a quarter, and a last instalment of 1 568,31.
        $joint = $this->loan($this->joint, ['name' => 'Prêt cuisine', 'principal_cents' => 1200000, 'rate_milli_percent' => 4000, 'instalments' => 8, 'frequency' => 'quarterly', 'first_due_on' => '2026-01-31']);

        $this->assertSame([85607, 27254, 156828], [$auto->payment_cents, $works->payment_cents, $joint->payment_cents]);
        $this->assertSame([12, 60, 8], array_map(fn (Loan $loan) => count($this->schedule($loan)), [$auto, $works, $joint]));
        $this->assertSame($this->reference(), $this->schedule($auto));
        $this->assertSame([['2026-01-20', 22941, 4313, 0, 0, 1477059, 'computed'], ['2026-02-20', 23007, 4247, 0, 0, 1454052, 'computed'], 1220308, ['2030-12-20', 27180, 78, 0, 0, 0, 'computed']],
            [$this->schedule($works)[1], $this->schedule($works)[2], $this->schedule($works)[12][5], $this->schedule($works)[60]]);
        // Quarters counted from the 31st of January: the 30th of April, the 31st of July and of October, then January again.
        $this->assertSame(['2026-01-31', '2026-04-30', '2026-07-31', '2026-10-31', '2027-01-31', '2027-04-30', '2027-07-31', '2027-10-31'], array_column($this->schedule($joint), 0));
        $this->assertSame([['2026-01-31', 144828, 12000, 0, 0, 1055172, 'computed'], ['2027-10-31', 155278, 1553, 0, 0, 0, 'computed']], [$this->schedule($joint)[1], $this->schedule($joint)[8]]);
        // Each belongs to its account, and the three are read apart.
        $this->assertSame(3, Loan::query()->count());
        $this->actingAs($this->bob);
        $this->assertSame(['Prêt cuisine'], Loan::query()->pluck('name')->all());
    }

    public function test_terms_out_of_bounds_are_refused(): void
    {
        $refused = [
            'Un crédit a un nom.' => ['name' => '   '],
            'Le capital emprunté est strictement positif' => ['principal_cents' => 0],
            'Le capital emprunté est strictement positif, et de '.$this->euros('100 000 000 000,00').' au plus.' => ['principal_cents' => 10000000000001],
            'Le taux annuel est compris entre 0 et 100 %.' => ['rate_milli_percent' => 100001],
            'Un crédit compte de 1 à 600 échéances.' => ['instalments' => 601],
            'Les échéances d’un crédit sont mensuelles, trimestrielles, semestrielles ou annuelles.' => ['frequency' => 'weekly'],
            'L’assurance par échéance est positive ou nulle' => ['insurance_cents' => -1],
            'Les frais de dossier sont positifs ou nuls' => ['fees_cents' => -1],
            'La première échéance ne précède pas la date du prêt.' => ['first_due_on' => '2026-01-04'],
            'L’échéance est strictement positive' => ['payment_cents' => 0],
        ];
        foreach ($refused as $message => $changes) {
            $this->assertStringContainsString($message, $this->refusal(fn () => $this->loan(null, $changes)));
        }
        $this->assertStringContainsString('Le taux annuel', $this->refusal(fn () => $this->loan(null, ['rate_milli_percent' => -1])));
        $this->assertStringContainsString('Un crédit compte', $this->refusal(fn () => $this->loan(null, ['instalments' => 0])));
        $this->assertSame(0, DB::table('loans')->count());

        // At the bounds: 100 000 000 000,00 at 100 % a year over 600 months is entered, and its schedule repays it to the cent.
        $most = $this->loan(null, ['principal_cents' => 10000000000000, 'rate_milli_percent' => 100000, 'instalments' => 600]);
        $schedule = $this->schedule($most);
        // A twelfth of the principal in interest each month at first — 8 333 333 333,33 —, and an instalment a cent above it.
        $this->assertSame([833333333334, 833333333333, 1, 10000000000000, 0], [$most->payment_cents, $schedule[1][2], $schedule[1][1], array_sum(array_column($schedule, 1)), $schedule[count($schedule)][5]]);
        // Repaid at once after a year at 100 %: as much interest as principal, 200 000 000 000,00 in one instalment.
        $once = $this->loan(null, ['principal_cents' => 10000000000000, 'rate_milli_percent' => 100000, 'instalments' => 1, 'frequency' => 'yearly']);
        $this->assertSame([20000000000000, [1 => ['2026-02-05', 10000000000000, 10000000000000, 0, 0, 0, 'computed']]], [$once->payment_cents, $this->schedule($once)]);
        $this->assertStringContainsString('L’échéance est strictement positive, et de '.$this->euros('200 000 000 000,00').' au plus.', $this->refusal(fn () => $this->loan(null, ['payment_cents' => 20000000000001])));
        $free = $this->loan(null, ['principal_cents' => 10000000000000, 'rate_milli_percent' => 0, 'instalments' => 600]);
        $this->assertSame([16666666667, 600, 16666666467], [$free->payment_cents, count($this->schedule($free)), $this->schedule($free)[600][1]]);
    }

    public function test_changing_the_terms_recalculates_nothing_until_it_is_asked_for(): void
    {
        $loan = $this->loan();
        $register = $this->register();

        // The rate was 4 %, not 5 %: the instalment of the loan is worked out again — 851,50 —, its schedule is not.
        $loan->amend($this->terms(['rate_milli_percent' => 4000, 'name' => 'Prêt voiture']));
        $this->assertSame([85150, false, 'Prêt voiture'], [$loan->refresh()->payment_cents, $loan->payment_given, $loan->name]);
        $this->assertSame($this->reference(), $this->schedule($loan));
        $this->assertSame('crédit modifié : nom, taux, échéance — Alice Martin', $this->history($loan)[2]);
        // Saved again as it is: nothing changed, nothing is noted.
        $loan->amend($this->terms(['rate_milli_percent' => 4000, 'name' => 'Prêt voiture']));
        $this->assertCount(3, $this->history($loan));

        // On request, the whole schedule: 818,17 + 33,33, 820,89 + 30,61… and a last instalment of 851,49 (848,66 + 2,83).
        $this->assertSame(12, $loan->recalculate());
        $schedule = $this->schedule($loan);
        $this->assertSame([['2026-02-05', 81817, 3333, 0, 0, 918183, 'computed'], ['2026-03-05', 82089, 3061, 0, 0, 836094, 'computed'], ['2027-01-05', 84866, 283, 0, 0, 0, 'computed']], [$schedule[1], $schedule[2], $schedule[12]]);
        $this->assertSame([1000000, 21799], [array_sum(array_column($schedule, 1)), array_sum(array_column($schedule, 2))]);
        $this->assertSame('échéancier recalculé en entier : 12 échéance(s) — Alice Martin', $this->history($loan)[3]);

        // The lender's own instalment, and an insurance: kept with the loan, and in the schedule once it is asked for.
        $loan->amend($this->terms(['rate_milli_percent' => 5000, 'payment_cents' => 86000, 'insurance_cents' => 1250]));
        $this->assertSame([86000, true, 0], [$loan->refresh()->payment_cents, $loan->payment_given, $this->schedule($loan)[1][3]]);
        $loan->recalculate();
        $this->assertSame([['2026-02-05', 81833, 4167, 1250, 0, 918167, 'computed'], ['2027-01-05', 80843, 337, 1250, 0, 0, 'computed']], [$this->schedule($loan)[1], $this->schedule($loan)[12]]);
        // A loan keeps its account, whatever is sent.
        $loan->account_id = $this->second->id;
        $this->assertSame('Un crédit garde son compte de prélèvement.', $this->refusal(fn () => $loan->save()));
        $this->assertSame($register, $this->register());
    }

    public function test_an_instalment_is_corrected_by_hand_and_what_is_left_follows_by_subtraction(): void
    {
        $loan = $this->loan();
        $register = $this->register();
        $this->actingAs($this->alice);

        // The lender took 900,00 of principal and 34,87 of interest on the 7th of April, with 2,00 of insurance and 5,00 of fees.
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-07'), 90000, 3487, 200, 500);
        $schedule = $this->schedule($loan);
        $this->assertSame(['2026-04-07', 90000, 3487, 200, 500, 746780, 'manual'], $schedule[3]);
        // What is left after each following instalment is 78,80 less than it was (900,00 − 821,20), and never below zero:
        // the last would be −78,80. Nothing else of them changes.
        $this->assertSame([4 => 664317, 5 => 581511, 6 => 498360, 7 => 414862, 8 => 331016, 9 => 246821, 10 => 162275, 11 => 77377, 12 => 0], array_map(fn (array $row) => $row[5], array_slice($schedule, 3, null, true)));
        foreach (range(4, 12) as $number) {
            $this->assertSame([self::DUE[$number], self::SCHEDULE[$number][0], self::SCHEDULE[$number][1], 0, 0, 'computed'], [...array_slice($schedule[$number], 0, 5), $schedule[$number][6]]);
        }
        $this->assertSame($this->reference([1, 2]), array_slice($schedule, 0, 2, true));
        // The schedule now repays 10 078,80 for 10 000,00 borrowed: it is said.
        $this->assertFalse($this->figures($loan)['settles']);
        $this->assertSame('échéance n° 3 corrigée — Alice Martin', $this->history($loan)[2]);

        // 800,00 instead: 21,20 more is left after each, and 21,20 are left at the end.
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-05'), 80000, 3487, 0, 0);
        $this->assertSame([3 => 756780, 4 => 674317, 5 => 591511, 6 => 508360, 7 => 424862, 8 => 341016, 9 => 256821, 10 => 172275, 11 => 87377, 12 => 2120], array_map(fn (array $row) => $row[5], array_slice($this->schedule($loan), 2, null, true)));
        $this->assertFalse($this->figures($loan)['settles']);
        // Back to what it was: the schedule repays the loan again; the instalment stays one corrected by hand.
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-05'), 82120, 3487, 0, 0);
        $this->assertSame(array_replace($this->reference(), [3 => ['2026-04-05', 82120, 3487, 0, 0, 754660, 'manual']]), $this->schedule($loan));
        $this->assertTrue($this->figures($loan)['settles']);

        // An instalment stays between its neighbours, repays no more than is left before it, and has no negative part.
        $third = $this->instalment($loan, 3);
        $this->assertStringContainsString('reste entre celle de l’échéance précédente et celle de la suivante', $this->refusal(fn () => $loan->correct($third, CarbonImmutable::parse('2026-03-04'), 82120, 3487, 0, 0)));
        $this->assertStringContainsString('reste entre', $this->refusal(fn () => $loan->correct($third, CarbonImmutable::parse('2026-05-06'), 82120, 3487, 0, 0)));
        $this->assertStringContainsString('ne dépasse pas le capital restant dû avant elle ('.$this->euros('8 367,80').')', $this->refusal(fn () => $loan->correct($third, CarbonImmutable::parse('2026-04-05'), 836781, 0, 0, 0)));
        $this->assertStringContainsString('positive ou nulle', $this->refusal(fn () => $loan->correct($third, CarbonImmutable::parse('2026-04-05'), 82120, -1, 0, 0)));
        // The same day as a neighbour is allowed; an instalment of another loan is none of this one.
        $loan->correct($third, CarbonImmutable::parse('2026-03-05'), 82120, 3487, 0, 0);
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $loan->correct($this->instalment($other, 3), CarbonImmutable::parse('2026-04-05'), 1, 1, 1, 1)));
        $this->assertSame($this->reference(), $this->schedule($other));
        // Correcting a schedule never writes on a line of the register.
        $this->assertSame($register, $this->register());
    }

    public function test_the_rest_of_a_schedule_is_recalculated_from_one_instalment_on(): void
    {
        $loan = $this->loan();
        $register = $this->register();
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-05'), 90000, 3487, 0, 0);

        // From the 7 467,80 left after the third instalment, at 5 % and 856,07 a month: nine instalments, the last
        // of 774,34 (771,13 + 3,21). The three before are kept as they are.
        $this->assertSame(9, $loan->recalculate($this->instalment($loan, 3)));
        $this->assertSame($this->reference([1, 2]) + [
            3 => ['2026-04-05', 90000, 3487, 0, 0, 746780, 'manual'],
            4 => ['2026-05-05', 82495, 3112, 0, 0, 664285, 'computed'], 5 => ['2026-06-05', 82839, 2768, 0, 0, 581446, 'computed'],
            6 => ['2026-07-05', 83184, 2423, 0, 0, 498262, 'computed'], 7 => ['2026-08-05', 83531, 2076, 0, 0, 414731, 'computed'],
            8 => ['2026-09-05', 83879, 1728, 0, 0, 330852, 'computed'], 9 => ['2026-10-05', 84228, 1379, 0, 0, 246624, 'computed'],
            10 => ['2026-11-05', 84579, 1028, 0, 0, 162045, 'computed'], 11 => ['2026-12-05', 84932, 675, 0, 0, 77113, 'computed'],
            12 => ['2027-01-05', 77113, 321, 0, 0, 0, 'computed'],
        ], $this->schedule($loan));
        $this->assertTrue($this->figures($loan)['settles']);
        $this->assertSame('suite recalculée après l’échéance n° 3 : 9 échéance(s) — Alice Martin', $this->history($loan)[3]);

        // 800,00 repaid by the third instead: the term of the loan does not move, and its last instalment repays the
        // 874,49 left — 878,13 with 3,64 of interest.
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-05'), 80000, 3487, 0, 0);
        $loan->recalculate($this->instalment($loan, 3));
        $schedule = $this->schedule($loan);
        $this->assertSame([12, ['2026-05-05', 82454, 3153, 0, 0, 674326, 'computed'], ['2026-12-05', 84889, 718, 0, 0, 87449, 'computed'], ['2027-01-05', 87449, 364, 0, 0, 0, 'computed']], [count($schedule), $schedule[4], $schedule[11], $schedule[12]]);

        // A payment set against a following instalment holds the schedule: it is detached first.
        $paid = $this->line($this->courant, '2026-05-05', -85607);
        $loan->match($this->instalment($loan, 4), $paid);
        $before = $this->schedule($loan);
        $this->assertStringContainsString('Une échéance suivante est déjà rapprochée d’un paiement : détachez-la d’abord', $this->refusal(fn () => $loan->recalculate($this->instalment($loan, 3))));
        $this->assertStringContainsString('détachez-la d’abord', $this->refusal(fn () => $loan->recalculate()));
        $this->assertSame($before, $this->schedule($loan));
        // From the instalment paid itself, the following ones are free to be worked out again.
        $this->assertSame(8, $loan->recalculate($this->instalment($loan, 4)));
        $this->assertSame($paid->id, $this->instalment($loan, 4)->transaction_id);
        $loan->unmatch($this->instalment($loan, 4));
        $this->assertSame(12, $loan->recalculate());
        $this->assertSame($this->reference(), $this->schedule($loan));

        // An instalment that no longer covers the first interest is refused with the terms that bring it: at 6 %,
        // 10 000,00 cost 50,00 a month, and 42,00 would never repay them.
        $loan->amend($this->terms(['payment_cents' => 4200]));
        $this->assertSame(Amortisation::INSUFFICIENT, $this->refusal(fn () => $loan->amend($this->terms(['payment_cents' => 4200, 'rate_milli_percent' => 6000]))));
        $this->assertSame([4200, 5000], [$loan->refresh()->payment_cents, $loan->rate_milli_percent]);
        $before = $this->schedule($loan);
        // Past the term of the loan, there is no day left to work a rest out for.
        $loan->amend($this->terms(['instalments' => 3]));
        $this->assertStringContainsString('allongez la durée du crédit', $this->refusal(fn () => $loan->recalculate($this->instalment($loan, 5))));
        $this->assertSame($before, $this->schedule($loan));
        $this->assertSame($register, DB::table('transactions')->where('id', '!=', $paid->id)->orderBy('id')->get()->toJson().DB::table('transaction_versions')->where('transaction_id', '!=', $paid->id)->orderBy('id')->get()->toJson());
    }

    public function test_an_early_repayment_shortens_the_loan(): void
    {
        $loan = $this->loan();
        $register = $this->register();

        // 2 000,00 repaid on the 20th of June, with 30,00 of fees: after the fifth instalment (5 893,91 left), 3 893,91 are left.
        // At 856,07 a month they are repaid in five instalments instead of seven: the last, of 515,61, on the 5th of November.
        $this->assertSame(5, $loan->repayEarly(CarbonImmutable::parse('2026-06-20'), 200000, 3000));
        $this->assertSame($this->reference([1, 2, 3, 4, 5]) + [
            6 => ['2026-06-20', 200000, 0, 0, 3000, 389391, 'manual'],
            7 => ['2026-07-05', 83985, 1622, 0, 0, 305406, 'computed'], 8 => ['2026-08-05', 84334, 1273, 0, 0, 221072, 'computed'],
            9 => ['2026-09-05', 84686, 921, 0, 0, 136386, 'computed'], 10 => ['2026-10-05', 85039, 568, 0, 0, 51347, 'computed'],
            11 => ['2026-11-05', 51347, 214, 0, 0, 0, 'computed'],
        ], $this->schedule($loan));
        $this->assertTrue($this->figures($loan)['settles']);
        $this->assertSame('remboursement anticipé de '.$this->euros('2 000,00').' le 20/06/2026 ; suite recalculée : 5 échéance(s) — Alice Martin', $this->history($loan)[2]);
        // Planned cost: 174,26 of interest on the first five instalments + 45,98 on the five that follow + 30,00 of fees.
        $this->assertSame([17426 + 4598, 3000, 17426 + 4598 + 3000], [$this->figures($loan)['planned']['interest'], $this->figures($loan)['planned']['fees'], $this->figures($loan)['planned']['cost']]);

        // Never more than is left on its day, never nothing; and fees are no income.
        $this->assertStringContainsString('ne dépasse pas le capital restant dû à sa date ('.$this->euros('3 893,91').')', $this->refusal(fn () => $loan->repayEarly(CarbonImmutable::parse('2026-06-25'), 389392, 0)));
        $this->assertStringContainsString('strictement positif', $this->refusal(fn () => $loan->repayEarly(CarbonImmutable::parse('2026-06-25'), 0, 0)));
        $this->assertStringContainsString('frais', $this->refusal(fn () => $loan->repayEarly(CarbonImmutable::parse('2026-06-25'), 1000, -1)));
        $this->assertCount(11, $this->schedule($loan));

        // A second one, on the very day the fifth instalment was due: it takes its place after it, and the early
        // repayment of the 20th — which would follow — is worked out again with the rest: it is gone.
        $loan->repayEarly(CarbonImmutable::parse('2026-06-05'), 100000, 0);
        $this->assertSame($this->reference([1, 2, 3, 4, 5]) + [
            6 => ['2026-06-05', 100000, 0, 0, 0, 489391, 'manual'],
            7 => ['2026-07-05', 83568, 2039, 0, 0, 405823, 'computed'], 8 => ['2026-08-05', 83916, 1691, 0, 0, 321907, 'computed'],
            9 => ['2026-09-05', 84266, 1341, 0, 0, 237641, 'computed'], 10 => ['2026-10-05', 84617, 990, 0, 0, 153024, 'computed'],
            11 => ['2026-11-05', 84969, 638, 0, 0, 68055, 'computed'], 12 => ['2026-12-05', 68055, 284, 0, 0, 0, 'computed'],
        ], $this->schedule($loan));

        // A payment set against an instalment that would be worked out again holds the schedule.
        $paid = $this->line($this->courant, '2026-06-05', -100000, 'VIR REMBOURSEMENT ANTICIPE EXEMPLE');
        $loan->match($this->instalment($loan, 6), $paid);
        $before = $this->schedule($loan);
        $this->assertStringContainsString('détachez-la d’abord', $this->refusal(fn () => $loan->repayEarly(CarbonImmutable::parse('2026-05-20'), 50000, 0)));
        $this->assertSame($before, $this->schedule($loan));
        // After it, the schedule is free: everything left, repaid on the 1st of July. Nothing follows.
        $this->assertSame(0, $loan->repayEarly(CarbonImmutable::parse('2026-07-01'), 489391, 0));
        $this->assertSame([7, ['2026-07-01', 489391, 0, 0, 0, 0, 'manual']], [count($this->schedule($loan)), $this->schedule($loan)[7]]);
        $this->assertTrue($this->figures($loan)['settles']);

        // Before the first instalment of another loan: it becomes its first line.
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $other->repayEarly(CarbonImmutable::parse('2026-01-20'), 500000, 0);
        $this->assertSame(['2026-01-20', 500000, 0, 0, 0, 500000, 'manual'], $this->schedule($other)[1]);
        $this->assertSame(['2026-02-05', 2026], [$this->schedule($other)[2][0], CarbonImmutable::parse($this->schedule($other)[count($this->schedule($other))][0])->year]);
        // Only one line was written in the register during all this: the one the test itself wrote.
        $this->assertSame($register, DB::table('transactions')->where('id', '!=', $paid->id)->orderBy('id')->get()->toJson().DB::table('transaction_versions')->where('transaction_id', '!=', $paid->id)->orderBy('id')->get()->toJson());
        $this->assertSame(1, DB::table('transactions')->count());
    }

    public function test_an_early_repayment_never_comes_before_the_loan(): void
    {
        // The loan was taken on the 5th of January 2026: nothing of it is repaid before that day.
        $loan = $this->loan();
        $before = $this->schedule($loan);
        foreach (['2026-01-04', '2025-06-20'] as $day) {
            $this->assertSame('Un remboursement anticipé ne précède pas la date du prêt (05/01/2026).', $this->refusal(fn () => $loan->repayEarly(CarbonImmutable::parse($day), 100000, 0)));
        }
        // Said on the page in the same words; nothing was written, not even a decision.
        $this->page($this->alice, ['detail' => $loan->id])->set('early.on', '2026-01-04')->set('early.principal', '1 000')->call('repayEarly', $loan->id)
            ->assertHasErrors('loans')->assertSee('Un remboursement anticipé ne précède pas la date du prêt (05/01/2026).');
        $this->assertSame([$before, 2], [$this->schedule($loan), count($this->history($loan))]);

        // On the day of the loan itself it is taken, before the first instalment: 10 000,00 − 1 000,00 = 9 000,00 left.
        $loan->repayEarly(CarbonImmutable::parse('2026-01-05'), 100000, 0);
        $this->assertSame(['2026-01-05', 100000, 0, 0, 0, 900000, 'manual'], $this->schedule($loan)[1]);
    }

    public function test_a_loan_is_not_entered_on_an_archived_account(): void
    {
        $this->second->forceFill(['archived_at' => now()])->save();
        $archived = 'Un compte archivé ne reçoit pas de nouveau crédit : remettez-le en service, ou choisissez un compte en service.';
        $this->assertSame($archived, $this->refusal(fn () => $this->loan($this->second)));
        // On a joint account too, for either member.
        $this->joint->forceFill(['archived_at' => now()])->save();
        $this->actingAs($this->bob);
        $this->assertSame($archived, $this->refusal(fn () => $this->loan($this->joint)));
        // Whoever does not see the account is told nothing of it, archived or not: not found.
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan($this->second)));
        $this->assertSame([0, 0], [DB::table('loans')->count(), DB::table('loan_instalments')->count()]);

        // A loan entered before its account was archived is still read and decided about: only a new one is refused.
        $this->actingAs($this->alice);
        $loan = $this->loan();
        $this->courant->forceFill(['archived_at' => now()])->save();
        $loan->amend($this->terms(['name' => 'Prêt soldé']));
        $this->assertSame(['Prêt soldé', 12], [$loan->refresh()->name, count($this->schedule($loan))]);
    }

    public function test_an_old_loan_is_followed_without_its_whole_bank_history(): void
    {
        // 100 000,00 at 3 % over 240 months since February 2020, followed from the 1st of January 2026: 554,60 a month.
        $loan = $this->loan(null, ['name' => 'Prêt immobilier', 'principal_cents' => 10000000, 'rate_milli_percent' => 3000, 'instalments' => 240, 'started_on' => '2020-01-05', 'first_due_on' => '2020-02-05', 'followed_from' => '2026-01-01']);
        $this->assertSame([55460, 240], [$loan->payment_cents, count($this->schedule($loan))]);

        // The 71 instalments due from February 2020 to December 2025 are deemed paid; six are due since and wait; 163 are to come.
        $this->assertSame(['deemed' => 71, 'unmatched' => 6, 'planned' => 163], array_count_values($this->states($loan)));
        $this->assertSame(['2025-12-05', '2026-01-05'], [$this->schedule($loan)[71][0], $this->schedule($loan)[72][0]]);
        $figures = $this->figures($loan);
        // Deemed repaid before the follow-up — an estimate —: 23 632,51 of principal and 15 744,09 of interest.
        $this->assertSame(['count' => 71, 'principal' => 2363251, 'interest' => 1574409, 'insurance' => 0, 'fees' => 0, 'cost' => 1574409], $figures['deemed']);
        // Nothing is paid by a payment. Left to repay, by the payments: 100 000,00 − 23 632,51 = 76 367,49; by the
        // schedule alone, after the instalment of the 5th of June 2026: 74 171,72.
        $this->assertSame([0, 0, 7636749, 7417172, 6], [$figures['matched']['count'], $figures['matched']['paid'], $figures['outstanding']['cents'], $figures['outstanding']['theoretical'], $figures['overdue']]);
        // That value rests on instalments deemed paid — an estimate —, and six instalments due since have no payment.
        $this->assertSame(['payments', true, 6], [$figures['outstanding']['origin'], $figures['outstanding']['estimated'], $figures['outstanding']['missing']]);
        $this->assertSame(['2026-07-05', 55460], [$figures['next']['on']->toDateString(), $figures['next']['total']]);

        // The six instalments of 2026 paid and set against their lines: 2 195,77 of principal more are repaid.
        foreach (range(72, 77) as $number) {
            $loan->match($this->instalment($loan, $number), $this->line($this->courant, $this->schedule($loan)[$number][0], -55460));
        }
        $figures = $this->figures($loan);
        $this->assertSame([6, 6 * 55460, 219577, 113183, 7636749 - 219577, 7417172, 0], [$figures['matched']['count'], $figures['matched']['paid'], $figures['matched']['principal'], $figures['matched']['interest'], $figures['outstanding']['cents'], $figures['outstanding']['theoretical'], $figures['overdue']]);
        // A real payment found for an instalment of before the follow-up: it is paid, and no longer only deemed paid.
        $loan->match($this->instalment($loan, 71), $this->line($this->courant, '2025-12-05', -55460));
        $figures = $this->figures($loan);
        $this->assertSame([70, 7, 'paid', 7417172], [$figures['deemed']['count'], $figures['matched']['count'], $this->states($loan)[71], $figures['outstanding']['cents']]);

        // Followed from the start instead: nothing is deemed paid, every instalment without a payment waits.
        $loan->amend($this->terms(['name' => 'Prêt immobilier', 'principal_cents' => 10000000, 'rate_milli_percent' => 3000, 'instalments' => 240, 'started_on' => '2020-01-05', 'first_due_on' => '2020-02-05']));
        $this->assertSame(['unmatched' => 70, 'paid' => 7, 'planned' => 163], array_count_values($this->states($loan)));
        $this->assertSame(10000000 - 219577 - 36277, $this->figures($loan)['outstanding']['cents']);
        // Followed from a day to come: what is due and unpaid is deemed paid, but no instalment to come ever is —
        // 163 stay planned, and what is left is what the schedule leaves today, 74 171,72.
        $loan->amend($this->terms(['name' => 'Prêt immobilier', 'principal_cents' => 10000000, 'rate_milli_percent' => 3000, 'instalments' => 240, 'started_on' => '2020-01-05', 'first_due_on' => '2020-02-05', 'followed_from' => '2030-01-01']));
        $this->assertSame(['deemed' => 70, 'paid' => 7, 'planned' => 163], array_count_values($this->states($loan)));
        $this->assertSame([7417172, 7417172], [$this->figures($loan)['outstanding']['cents'], $this->figures($loan)['outstanding']['theoretical']]);
    }

    public function test_a_loan_is_ended_and_reopened_by_a_person(): void
    {
        $loan = $this->loan();
        $this->assertFalse($loan->isEnded());
        $loan->end(CarbonImmutable::today());
        $this->assertSame(['2026-06-15', true], [$loan->refresh()->ended_on?->toDateString(), $loan->isEnded()]);
        // Its schedule stays, with its states.
        $this->assertSame($this->reference(), $this->schedule($loan));
        $loan->reopen();
        $this->assertNull($loan->refresh()->ended_on);
        $this->assertSame(['crédit créé — Alice Martin', 'échéancier calculé : 12 échéance(s) — Alice Martin', 'crédit terminé — Alice Martin', 'crédit rouvert — Alice Martin'], $this->history($loan));
        $this->assertSame(12, LoanInstalment::withoutGlobalScope(VisibleToCurrentUser::class)->count());
    }
}
