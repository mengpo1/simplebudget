<?php

namespace Tests\Feature\Loans;

use App\Livewire\Dashboard;
use App\Loans\Overview;
use App\Models\Loan;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * What is left to repay of a loan (AD-024, B): four values, each always named — by the schedule
 * alone, by the payments, observed on a day, updated from an observation —, the one that is kept,
 * where it comes from and what is to be known of it: an estimate, payments that are missing, figures
 * that do not hold together and are never brought back to zero in silence.
 *
 * The loan is the one of LoanCase, read on Thursday 20 August 2026: seven instalments are due. The
 * bank took 856,07 for each but the fourth, which is set against nothing: the first on 5 February,
 * the second on 6 March — a day after it was due —, the third on 5 April, the fifth on 5 June, the
 * sixth on 7 July, the seventh on 5 August.
 *
 * Every expected amount was worked out apart from the code under test, by hand, from the principal
 * of each instalment (LoanCase::SCHEDULE): 814,40 · 817,80 · 821,20 · 824,63 · 828,06 · 831,51 ·
 * 834,98, and what the schedule leaves after each: 9 185,60 · 8 367,80 · 7 546,60 · 6 721,97 ·
 * 5 893,91 · 5 062,40 · 4 227,42.
 */
class LoanOutstandingTest extends LoanCase
{
    private Loan $loan;

    /** @var array<int, Transaction> the line the bank wrote for each instalment paid, by number */
    private array $paid = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-08-20 12:00'));
        $this->loan = $this->loan();
        foreach ([1 => '2026-02-05', 2 => '2026-03-06', 3 => '2026-04-05', 5 => '2026-06-05', 6 => '2026-07-07', 7 => '2026-08-05'] as $number => $on) {
            $this->paid[$number] = $this->line($this->courant, $on, -85607);
            $this->loan->match($this->instalment($this->loan, $number), $this->paid[$number]);
        }
    }

    /**
     * The value kept on a day, in short: its amount, where it comes from, the day observed, whether
     * it is an estimate, and how many instalments due have no payment that counts.
     *
     * @return array{?int, string, ?string, bool, int}
     */
    private function kept(Loan $loan, string $on): array
    {
        $value = $this->outstanding($loan, $on);

        return [$value['cents'], $value['origin'], $value['observed_on'], $value['estimated'], $value['missing']];
    }

    public function test_the_schedule_and_the_payments_each_give_a_value_for_any_day(): void
    {
        // On the day of the tests. By the schedule alone, after the seventh instalment: 4 227,42. By the payments:
        // 10 000,00 − (814,40 + 817,80 + 821,20 + 828,06 + 831,51 + 834,98) = 10 000,00 − 4 947,95 = 5 052,05 — an estimate,
        // every split being worked out here —, and the fourth instalment has no payment: the history is incomplete.
        $this->assertSame([
            'cents' => 505205, 'origin' => 'payments', 'observed_on' => null, 'estimated' => true, 'missing' => 1, 'incoherent' => false, 'base' => 1000000, 'repaid' => 494795,
            'theoretical' => 422742, 'payments' => 505205, 'observed' => null, 'updated' => null,
        ], $this->outstanding($this->loan, '2026-08-20'));
        $this->assertSame($this->outstanding($this->loan, '2026-08-20'), array_replace($this->figures($this->loan)['outstanding'], ['observed_on' => null]));

        // Day by day. The schedule follows the days instalments are due; the payments follow the days the bank dated
        // them: the second instalment, due on the 5th of March, repays its 817,80 on the 6th only.
        $expected = [
            // day => [by the schedule alone, by the payments, instalments due without a payment that counts]
            '2026-01-05' => [1000000, 1000000, 0],
            '2026-02-04' => [1000000, 1000000, 0],
            '2026-02-05' => [918560, 918560, 0],
            '2026-03-05' => [836780, 918560, 0],
            '2026-03-06' => [836780, 836780, 0],
            '2026-04-05' => [754660, 754660, 0],
            '2026-05-04' => [754660, 754660, 0],
            '2026-05-05' => [672197, 754660, 1],
            '2026-06-04' => [672197, 754660, 1],
            '2026-06-05' => [589391, 671854, 1],
            '2026-07-05' => [506240, 671854, 1],
            '2026-07-07' => [506240, 588703, 1],
            '2026-08-05' => [422742, 505205, 1],
            // Days to come: the schedule goes on — 852,57 are left after the instalment of the 5th of December —, no
            // payment is known, and an instalment that is to come today is no hole in the history.
            '2026-12-31' => [85257, 505205, 1],
            '2027-01-05' => [0, 505205, 1],
        ];
        foreach ($expected as $day => [$theoretical, $payments, $missing]) {
            $value = $this->outstanding($this->loan, $day);
            $this->assertSame([$theoretical, $payments, $payments, 'payments', $missing], [$value['theoretical'], $value['payments'], $value['cents'], $value['origin'], $value['missing']], "On {$day}.");
        }
        // Nothing was taken off before the first payment: the value is what was borrowed, and no estimate.
        $this->assertSame([1000000, 'payments', null, false, 0], $this->kept($this->loan, '2026-02-04'));
        $this->assertSame([918560, 'payments', null, true, 0], $this->kept($this->loan, '2026-02-05'));

        // Before the day the loan was taken, there is no loan: no debt, and no other value.
        $this->assertSame([
            'cents' => 0, 'origin' => 'none', 'observed_on' => null, 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => null, 'repaid' => null,
            'theoretical' => null, 'payments' => null, 'observed' => null, 'updated' => null,
        ], $this->outstanding($this->loan, '2026-01-04'));
    }

    public function test_one_reading_answers_for_every_day_without_reading_again(): void
    {
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 670000);
        $read = Overview::read($this->loan, CarbonImmutable::today());

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $values = [];
        foreach (CarbonPeriod::create('2026-01-01', '2027-01-31') as $day) {
            $values[$day->toDateString()] = Overview::outstandingOn($read, CarbonImmutable::parse($day->toDateString()))['cents'];
        }
        $this->assertSame(0, $queries, 'Working out a value for a day read the database.');
        // 396 days, of which: before the loan, by the payments, on the day observed, and updated since.
        $this->assertSame([396, 0, 1000000, 754660, 670000, 420545], [count($values), $values['2026-01-04'], $values['2026-01-05'], $values['2026-05-30'], $values['2026-05-31'], $values['2026-08-20']]);
    }

    public function test_an_observation_is_what_the_value_kept_starts_from(): void
    {
        // The lender says 6 700,00 were left at the end of the 31st of May.
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 670000);

        // The day before, there is no observation yet: the value is the one by the payments — 10 000,00 − 2 453,40 = 7 546,60.
        $this->assertSame([754660, 'payments', null, true, 1], $this->kept($this->loan, '2026-05-30'));
        // On the day observed and until a payment is dated after it: what was observed, as it was — no estimate, and
        // the fourth instalment, due before, is no hole any more: it is in the amount observed.
        $this->assertSame([670000, 'observed', '2026-05-31', false, 0], $this->kept($this->loan, '2026-05-31'));
        $this->assertSame([670000, 'observed', '2026-05-31', false, 0], $this->kept($this->loan, '2026-06-04'));
        // From the 5th of June, updated: 6 700,00 − 828,06 = 5 871,94; then − 831,51 on the 7th of July = 5 040,43; then
        // − 834,98 on the 5th of August = 4 205,45. Splits worked out here: an estimate.
        $this->assertSame([587194, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-06-05'));
        $this->assertSame([587194, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-07-06'));
        $this->assertSame([504043, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-07-15'));
        // Each value keeps its name beside the one that is kept; what the value kept starts from and what was taken off it.
        $this->assertSame([
            'cents' => 420545, 'origin' => 'updated', 'observed_on' => '2026-05-31', 'estimated' => true, 'missing' => 0, 'incoherent' => false, 'base' => 670000, 'repaid' => 249455,
            'theoretical' => 422742, 'payments' => 505205, 'observed' => 670000, 'updated' => 420545,
        ], $this->outstanding($this->loan, '2026-08-20'));

        // A second observation: 5 000,00 at the end of the 31st of July. Before that day the first still holds; from it
        // on, the second: 5 000,00, then − 834,98 on the 5th of August = 4 165,02.
        $this->loan->addObservation(CarbonImmutable::parse('2026-07-31'), 500000);
        $this->assertSame([504043, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-07-15'));
        $this->assertSame([504043, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-07-30'));
        $this->assertSame([500000, 'observed', '2026-07-31', false, 0], $this->kept($this->loan, '2026-07-31'));
        $this->assertSame([416502, 'updated', '2026-07-31', true, 0], $this->kept($this->loan, '2026-08-20'));
        // What it starts from, what was taken off, and the three other names: by the payments, observed, updated.
        $this->assertSame([500000, 83498, 505205, 500000, 416502], array_values(array_intersect_key($this->outstanding($this->loan, '2026-08-20'), array_flip(['base', 'repaid', 'payments', 'observed', 'updated']))));
    }

    public function test_only_payments_the_bank_dated_after_the_day_observed_are_taken_off(): void
    {
        // Observed on the very day a payment is dated: 5 880,00 at the end of the 5th of June. The 828,06 repaid that day
        // are in the amount observed already: nothing is taken off before the payment of the 7th of July — 5 880,00 − 831,51.
        $this->loan->addObservation(CarbonImmutable::parse('2026-06-05'), 588000);
        $this->assertSame([588000, 'observed', '2026-06-05', false, 0], $this->kept($this->loan, '2026-06-05'));
        $this->assertSame([588000, 'observed', '2026-06-05', false, 0], $this->kept($this->loan, '2026-07-06'));
        $this->assertSame([504849, 'updated', '2026-06-05', true, 0], $this->kept($this->loan, '2026-07-07'));

        // Observed on the day an instalment was due, its payment dated the day after: 9 185,60 at the end of the 5th of
        // March. The day of the bank counts, never the day the instalment was due: 817,80 are taken off on the 6th.
        $this->loan->addObservation(CarbonImmutable::parse('2026-03-05'), 918560);
        $this->assertSame([918560, 'observed', '2026-03-05', false, 0], $this->kept($this->loan, '2026-03-05'));
        $this->assertSame([836780, 'updated', '2026-03-05', true, 0], $this->kept($this->loan, '2026-03-06'));
        // 8 367,80 − 821,20 on the 5th of April = 7 546,60. The fourth instalment, due on the 5th of May — after the day
        // observed —, has no payment: the debt is perhaps overstated, and it is said. From the 5th of June the later
        // observation holds, and that instalment was due before it.
        $this->assertSame([754660, 'updated', '2026-03-05', true, 0], $this->kept($this->loan, '2026-05-04'));
        $this->assertSame([754660, 'updated', '2026-03-05', true, 1], $this->kept($this->loan, '2026-06-04'));
        $this->assertSame([588000, 'observed', '2026-06-05', false, 0], $this->kept($this->loan, '2026-06-05'));
        // The value by the payments is not changed by any observation: it keeps its own name and its own amount.
        $this->assertSame([836780, 671854, 505205], [$this->outstanding($this->loan, '2026-03-06')['payments'], $this->outstanding($this->loan, '2026-06-05')['payments'], $this->outstanding($this->loan, '2026-08-20')['payments']]);
    }

    public function test_instalments_deemed_paid_are_an_estimate_and_are_never_taken_off_an_observation(): void
    {
        // The same loan on another account, followed from the 1st of April: its first two instalments are deemed paid,
        // the third is paid on the 5th of April, nothing else is set.
        $old = $this->loan($this->second, ['name' => 'Prêt ancien', 'followed_from' => '2026-04-01']);
        $old->match($this->instalment($old, 3), $this->line($this->second, '2026-04-05', -85607));
        $this->assertSame(['deemed', 'deemed', 'paid', 'unmatched', 'unmatched', 'unmatched', 'unmatched', 'planned'], array_slice($this->states($old), 0, 8));

        // By the payments: an instalment deemed paid counts from the day it was due. 10 000,00 − 814,40 on the 20th of
        // February; − 817,80 − 821,20 more on the 20th of April: 7 546,60 — always an estimate.
        $this->assertSame([1000000, 'payments', null, false, 0], $this->kept($old, '2026-02-04'));
        $this->assertSame([918560, 'payments', null, true, 0], $this->kept($old, '2026-02-20'));
        $this->assertSame([754660, 'payments', null, true, 0], $this->kept($old, '2026-04-20'));
        $this->assertSame([754660, 'payments', null, true, 4], $this->kept($old, '2026-08-20'));

        // The lender says 9 000,00 were left at the end of the 10th of February. The instalment of the 5th of March is
        // deemed paid: it is no payment, and is never taken off what was observed — it is a hole in the history, and
        // it is said. The payment of the 5th of April is taken off: 9 000,00 − 821,20 = 8 178,80.
        $old->addObservation(CarbonImmutable::parse('2026-02-10'), 900000);
        $this->assertSame([900000, 'observed', '2026-02-10', false, 0], $this->kept($old, '2026-02-10'));
        $this->assertSame([900000, 'observed', '2026-02-10', false, 1], $this->kept($old, '2026-03-05'));
        $this->assertSame([817880, 'updated', '2026-02-10', true, 1], $this->kept($old, '2026-04-20'));
        // Today: the same amount, and five instalments due since the day observed without a payment that counts.
        $this->assertSame([817880, 'updated', '2026-02-10', true, 5], $this->kept($old, '2026-08-20'));
        $this->assertSame([900000, 82120, 754660], [$this->outstanding($old, '2026-08-20')['base'], $this->outstanding($old, '2026-08-20')['repaid'], $this->outstanding($old, '2026-08-20')['payments']]);

        // A schedule given by the lender is no estimate: the same payment, read in it, takes the same 821,20 off.
        $old->replaceSchedule(array_map(fn (int $number) => ['due_on' => self::DUE[$number], 'principal' => self::SCHEDULE[$number][0], 'interest' => self::SCHEDULE[$number][1], 'insurance' => 0, 'fees' => 0, 'balance' => self::SCHEDULE[$number][2]], array_keys(self::SCHEDULE)));
        $this->assertSame([817880, 'updated', '2026-02-10', false, 5], $this->kept($old, '2026-08-20'));
    }

    public function test_figures_that_do_not_hold_together_are_never_brought_back_to_zero(): void
    {
        // The lender is said to have 1 000,00 left at the end of the 31st of May: 828,06 are repaid on the 5th of June
        // — 171,94 are left —, then 831,51 on the 7th of July: more than what was left.
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 100000);
        $this->assertSame([100000, 'observed', '2026-05-31', false, 0], $this->kept($this->loan, '2026-05-31'));
        $this->assertSame([17194, 'updated', '2026-05-31', true, 0], $this->kept($this->loan, '2026-07-06'));
        // No value is kept — not zero —, and the terms are given: 2 494,55 repaid since for 1 000,00 observed. The
        // value by the payments keeps its own amount.
        $this->assertSame([
            'cents' => null, 'origin' => 'updated', 'observed_on' => '2026-05-31', 'estimated' => true, 'missing' => 0, 'incoherent' => true, 'base' => 100000, 'repaid' => 249455,
            'theoretical' => 422742, 'payments' => 505205, 'observed' => 100000, 'updated' => null,
        ], $this->outstanding($this->loan, '2026-08-20'));
        $this->assertSame([null, true, 165957], [$this->outstanding($this->loan, '2026-07-07')['cents'], $this->outstanding($this->loan, '2026-07-07')['incoherent'], $this->outstanding($this->loan, '2026-07-07')['repaid']]);

        // The page says it is not known, and why — and prints no amount for the value kept.
        $page = $this->page($this->alice, ['detail' => $this->loan->id])->assertSeeInOrder([
            'Capital restant dû retenu au 20/08/2026', '<p class="value unknown">inconnu</p>', 'actualisé depuis le constat du 31/05/2026',
            'Incohérence : '.$this->euros('2 494,55').' de capital remboursé', 'depuis le constat du 31/05/2026, pour '.$this->euros('1 000,00').' constatés.',
            'Aucune valeur n\'est retenue, et rien n\'est compté pour zéro : corrigez le constat, l\'échéancier ou les rapprochements.',
            'Capital restant dû théorique au 20/08/2026', $this->euros('4 227,42'), 'Capital restant dû d\'après les paiements', $this->euros('5 052,05'), 'Dernier constat', $this->euros('1 000,00'),
        ], false);
        // The tile of the value kept prints its terms, and no amount as a value: neither a figure nor a zero.
        $tile = Str::between($page->html(), 'Capital restant dû retenu au 20/08/2026', 'Capital restant dû théorique au 20/08/2026');
        $this->assertStringNotContainsString('<p class="value">', $tile);
        $this->assertSame(1, substr_count($tile, 'class="value'));
        $this->assertDoesNotMatchRegularExpression('/[^0-9]0,00/u', $tile);
        // The home page leaves it out of the sum and says the sum is not whole; alone, nothing is summed at all — and a
        // value that is not kept comes from nowhere: no origin is counted for it.
        $this->assertSame(['cents' => 0, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 1], Overview::outstanding(null, CarbonImmutable::today()));
        $home = Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder([
            'Capital restant dû', '<p class="value unknown">inconnu</p>', 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :', '0 constatée(s), 0 actualisée(s) depuis un constat,', '0 d\'après les paiements.',
            'Incohérence pour 1 d\'entre eux : aucune valeur n\'est retenue pour eux, et le total est incomplet.',
        ], false);
        $this->assertStringNotContainsString('€', Str::between($home->html(), '<p class="label">Capital restant dû</p>', 'Valeur retenue, sur 1 crédit(s)'));
        $this->assertStringNotContainsString('1 actualisée(s)', $home->html());

        // By the payments too. The principal of the loan is corrected to 4 000,00 while its schedule still repays
        // 10 000,00: 4 947,95 are repaid for 4 000,00 borrowed. Not zero: no value.
        $this->loan->removeObservation($this->loan->observations()->sole());
        $this->assertSame([505205, 'payments', null, true, 1], $this->kept($this->loan, '2026-08-20'));
        $this->loan->amend($this->terms(['principal_cents' => 400000]));
        $this->assertSame([
            'cents' => null, 'origin' => 'payments', 'observed_on' => null, 'estimated' => true, 'missing' => 1, 'incoherent' => true, 'base' => 400000, 'repaid' => 494795,
            'theoretical' => 422742, 'payments' => null, 'observed' => null, 'updated' => null,
        ], $this->outstanding($this->loan, '2026-08-20'));
        $this->page($this->alice, ['detail' => $this->loan->id])->assertSeeInOrder([
            'Capital restant dû retenu au 20/08/2026', '<p class="value unknown">inconnu</p>', 'd\'après les paiements',
            'Incohérence : '.$this->euros('4 947,95').' de capital remboursé', 'pour '.$this->euros('4 000,00').' empruntés.',
            'Aucune valeur n\'est retenue, et rien n\'est compté pour zéro : corrigez l\'échéancier ou les rapprochements.',
            'Capital restant dû d\'après les paiements', '<p class="value unknown">inconnu</p>', 'Incohérence : le capital des échéances payées ou réputées payées dépasse le capital emprunté.',
        ], false);
        // An observation puts the loan back on its feet: 3 000,00 at the end of the 10th of August, nothing paid since.
        $this->loan->addObservation(CarbonImmutable::parse('2026-08-10'), 300000);
        $this->assertSame([300000, 'observed', '2026-08-10', false, 0], $this->kept($this->loan, '2026-08-20'));
        $this->assertNull($this->outstanding($this->loan, '2026-08-20')['payments']);
    }

    public function test_the_origins_counted_are_those_of_the_values_kept_and_of_no_loan_without_one(): void
    {
        // The loan followed does not hold together — 1 000,00 observed at the end of May, 2 494,55 repaid since —: no
        // value is kept for it, though it would have been one updated from an observation.
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 100000);
        $this->assertSame([null, 'updated', true], [$this->outstanding($this->loan, '2026-08-20')['cents'], $this->outstanding($this->loan, '2026-08-20')['origin'], $this->outstanding($this->loan, '2026-08-20')['incoherent']]);
        $tile = fn (array $query = []) => Livewire::actingAs($this->alice)->withQueryParams($query)->test(Dashboard::class);

        // Alone: one loan, no value, no origin.
        $alone = ['cents' => 0, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 1];
        $this->assertSame($alone, Overview::outstanding(null, CarbonImmutable::today()));
        $this->assertSame($alone, $tile()->viewData('loans'));

        // Beside a loan of the joint account observed today — 9 000,00, as the lender says —: two loans, one value in
        // the sum, and one origin counted — the one of that value.
        $this->loan($this->joint, ['name' => 'Prêt constaté'])->addObservation(CarbonImmutable::parse('2026-08-20'), 900000);
        $both = ['cents' => 900000, 'count' => 2, 'origins' => ['observed' => 1, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 1];
        $this->assertSame($both, Overview::outstanding(null, CarbonImmutable::today()));
        $home = $tile()->assertSeeInOrder([
            'Capital restant dû', $this->euros('9 000,00'), 'partiel', 'Valeur retenue, sur 2 crédit(s) en cours de ces comptes :',
            '1 constatée(s), 0 actualisée(s) depuis un constat,', '0 d\'après les paiements.',
            'Incohérence pour 1 d\'entre eux : aucune valeur n\'est retenue pour eux, et le total est incomplet.',
        ], false);
        $this->assertSame($both, $home->viewData('loans'));
        // Each account alone says the same of its own loan.
        $this->assertSame($alone, Overview::outstanding([$this->courant], CarbonImmutable::today()));
        $this->assertSame(['cents' => 900000, 'count' => 1, 'origins' => ['observed' => 1, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 0], Overview::outstanding([$this->joint], CarbonImmutable::today()));
    }

    public function test_the_value_follows_a_payment_detached_and_a_line_removed_then_restored(): void
    {
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 670000);
        $read = fn (): array => array_values(array_intersect_key($this->outstanding($this->loan, '2026-08-20'), array_flip(['cents', 'origin', 'missing', 'payments'])));
        // 6 700,00 − 828,06 − 831,51 − 834,98 = 4 205,45; by the payments: 5 052,05.
        $this->assertSame([420545, 'updated', 0, 505205], $read());

        // The payment of the sixth instalment is detached: its 831,51 are no longer taken off, and the instalment, due
        // since the day observed, has no payment — 5 036,96; by the payments, 5 883,56. Set again: as before.
        $this->loan->unmatch($this->instalment($this->loan, 6));
        $this->assertSame([503696, 'updated', 1, 588356], $read());
        $this->loan->match($this->instalment($this->loan, 6), $this->paid[6]);
        $this->assertSame([420545, 'updated', 0, 505205], $read());

        // The line of the seventh is removed from the register: the link sleeps, its 834,98 are no longer taken off —
        // 5 040,43; by the payments, 5 887,03. Restored: as before, nothing having been written by the loan.
        $line = Transaction::query()->findOrFail($this->paid[7]->id);
        $line->delete();
        $this->assertSame([504043, 'updated', 1, 588703], $read());
        $line->restore();
        $this->assertSame([420545, 'updated', 0, 505205], $read());

        // A payment re-dated by the bank moves with its day: the seventh, dated the 21st of May — before the day
        // observed —, is in the amount observed already and is not taken off; the instalment is no hole: it is paid.
        $line->update(['booked_on' => '2026-05-21']);
        $this->assertSame([504043, 'updated', 0, 505205], $read());
    }

    public function test_a_loan_that_is_over_or_not_yet_taken_owes_nothing_and_it_is_said(): void
    {
        // Said to be over on the 10th of August: until the day before, what is left is worked out as for any loan; from
        // that day on nothing is left, and the origin says why. The other values keep what they say, under their names.
        $this->loan->end(CarbonImmutable::parse('2026-08-10'));
        $this->assertSame([505205, 'payments', null, true, 1], $this->kept($this->loan, '2026-08-09'));
        $this->assertSame([
            'cents' => 0, 'origin' => 'ended', 'observed_on' => null, 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => null, 'repaid' => null,
            'theoretical' => 422742, 'payments' => 505205, 'observed' => null, 'updated' => null,
        ], $this->outstanding($this->loan, '2026-08-10'));
        $this->assertSame([0, 'ended'], array_slice($this->kept($this->loan, '2026-08-20'), 0, 2));
        // It is no debt of today any more: the home page counts neither the loan nor an amount.
        $nothing = ['cents' => 0, 'count' => 0, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 0];
        $this->assertSame($nothing, Overview::outstanding(null, CarbonImmutable::today()));
        $this->page($this->alice)->assertSeeInOrder(['Vos crédits', 'Prêt auto', $this->euros('0,00'), 'crédit terminé : plus rien n\'est dû', $this->euros('4 227,42'), $this->euros('5 052,05'), 'terminé le 10/08/2026'], false);

        // A loan to be taken on the 1st of September: today it does not exist — no debt, no value, and the page says so.
        $coming = $this->loan($this->second, ['name' => 'Prêt à venir', 'started_on' => '2026-09-01', 'first_due_on' => '2026-10-01']);
        $this->assertSame([0, 'none', null, null], array_values(array_intersect_key($this->outstanding($coming, '2026-08-31'), array_flip(['cents', 'origin', 'theoretical', 'payments']))));
        $this->assertSame([1000000, 'payments', 1000000, 1000000], array_values(array_intersect_key($this->outstanding($coming, '2026-09-01'), array_flip(['cents', 'origin', 'theoretical', 'payments']))));
        $this->assertSame($nothing, Overview::outstanding(null, CarbonImmutable::today()));
        $this->page($this->alice)->assertSeeInOrder(['Vos crédits', 'Prêt auto', 'crédit terminé : plus rien n\'est dû', 'Prêt à venir', $this->euros('0,00'), 'crédit pas encore commencé : rien n\'est dû'], false);
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('0,00'), 'Valeur retenue, sur 0 crédit(s) en cours de ces comptes.'], false);

        // Reopened, the first loan is a debt again: 5 052,05, by the payments.
        $this->loan->reopen();
        $this->assertSame([505205, 'payments', null, true, 1], $this->kept($this->loan, '2026-08-20'));
        $this->assertSame(['cents' => 505205, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 1], 'estimated' => 1, 'incomplete' => 1, 'incoherent' => 0], Overview::outstanding(null, CarbonImmutable::today()));
    }

    public function test_the_home_page_sums_the_values_kept_and_says_where_they_come_from(): void
    {
        // The loan followed, updated from an observation: 4 205,45 — an estimate.
        $this->loan->addObservation(CarbonImmutable::parse('2026-05-31'), 670000);
        // On the joint account: one loan observed today — 9 000,00, as the lender says —, and one nothing is known of
        // but its schedule: 10 000,00 by the payments, seven instalments due without any.
        $observed = $this->loan($this->joint, ['name' => 'Prêt constaté']);
        $observed->addObservation(CarbonImmutable::parse('2026-08-20'), 900000);
        $this->loan($this->joint, ['name' => 'Prêt sans paiement']);
        // On the second account: a loan said to be repaid at the end of the 1st of February, whose first instalment was
        // paid on the 5th all the same — 814,40 repaid for nothing observed: no value.
        $wrong = $this->loan($this->second, ['name' => 'Prêt incohérent']);
        $wrong->addObservation(CarbonImmutable::parse('2026-02-01'), 0);
        $wrong->match($this->instalment($wrong, 1), $this->line($this->second, '2026-02-05', -85607));
        $this->assertSame([null, 'updated', true], [$this->outstanding($wrong, '2026-08-20')['cents'], $this->outstanding($wrong, '2026-08-20')['origin'], $this->outstanding($wrong, '2026-08-20')['incoherent']]);

        // 4 205,45 + 9 000,00 + 10 000,00 = 23 205,45, on four loans — the fourth being out of the sum, and of the origins
        // counted: three values kept, one of each origin.
        $everything = ['cents' => 2320545, 'count' => 4, 'origins' => ['observed' => 1, 'updated' => 1, 'payments' => 1], 'estimated' => 1, 'incomplete' => 1, 'incoherent' => 1];
        $this->assertSame($everything, Overview::outstanding(null, CarbonImmutable::today()));
        $tile = fn (array $query = []) => Livewire::actingAs($this->alice)->withQueryParams($query)->test(Dashboard::class);
        $home = $tile()->assertSeeInOrder([
            'Capital restant dû', $this->euros('23 205,45'), 'partiel', 'Valeur retenue, sur 4 crédit(s) en cours de ces comptes :',
            '1 constatée(s), 1 actualisée(s) depuis un constat,', '1 d\'après les paiements.',
            'Estimation pour 1 d\'entre eux : une ventilation calculée ou une échéance réputée payée entre dans le calcul.',
            'Historique de paiements incomplet pour 1 d\'entre eux : la dette est peut-être surestimée.',
            'Incohérence pour 1 d\'entre eux : aucune valeur n\'est retenue pour eux, et le total est incomplet.', 'href="'.route('loans').'"',
        ], false);
        $this->assertSame($everything, $home->viewData('loans'));

        // On the accounts ticked only. The joint account: 19 000,00, nothing estimated, nothing incoherent — and no word of either.
        $this->assertSame(['cents' => 1900000, 'count' => 2, 'origins' => ['observed' => 1, 'updated' => 0, 'payments' => 1], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0], Overview::outstanding([$this->joint], CarbonImmutable::today()));
        $tile(['comptes' => $this->joint->id])->assertSeeInOrder(['Capital restant dû', $this->euros('19 000,00'), 'Valeur retenue, sur 2 crédit(s) en cours de ces comptes :', '1 constatée(s), 0 actualisée(s) depuis un constat,', '1 d\'après les paiements.'], false)
            ->assertDontSee('partiel')->assertDontSee('Estimation pour')->assertDontSee('Incohérence pour');
        // The second account alone: its only loan has no value — nothing is summed, and nothing is shown as an amount.
        $alone = $tile(['comptes' => $this->second->id])->assertSeeInOrder(['Capital restant dû', '<p class="value unknown">inconnu</p>', 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :', 'Incohérence pour 1 d\'entre eux'], false);
        $this->assertStringNotContainsString('€', Str::between($alone->html(), '<p class="label">Capital restant dû</p>', 'Valeur retenue, sur 1 crédit(s)'));
        // Bob reads the two loans of the joint account, and nothing of the others: neither their amounts nor what is said of them.
        $his = Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('19 000,00'), 'Valeur retenue, sur 2 crédit(s) en cours de ces comptes :'], false)
            ->assertDontSee($this->euros('23 205,45'))->assertDontSee($this->euros('4 205,45'))->assertDontSee('Estimation pour')->assertDontSee('Incohérence pour');
        $this->assertSame(['cents' => 1900000, 'count' => 2, 'origins' => ['observed' => 1, 'updated' => 0, 'payments' => 1], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0], $his->viewData('loans'));
    }
}
