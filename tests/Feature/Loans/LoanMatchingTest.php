<?php

namespace Tests\Feature\Loans;

use App\Enums\TransactionKind;
use App\Loans\Overview;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\Transfer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The payment of an instalment (REQ-20, AD-022): a line of the register that is already there, set
 * against the instalment by a person — proposed when it is the only one that fits, never applied
 * alone, never a second line. Where an instalment stands is read each time, and a line that stops
 * being a payment pays nothing while that lasts, without any guard on the line.
 *
 * The loan is the one of LoanCase: 856,07 a month from the 5th of February 2026. Its first three
 * instalments were taken as planned, the fourth for 800,00 only, the fifth for 900,00.
 */
class LoanMatchingTest extends LoanCase
{
    private Loan $loan;

    /** @var array<int, Transaction> the line the bank wrote for each instalment due, by number */
    private array $paid = [];

    private Transaction $salary;

    private Transaction $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loan = $this->loan();
        foreach ([1 => ['2026-02-05', -85607], 2 => ['2026-03-06', -85607], 3 => ['2026-04-07', -85607], 4 => ['2026-05-05', -80000], 5 => ['2026-06-05', -90000]] as $number => [$on, $cents]) {
            $this->paid[$number] = $this->line($this->courant, $on, $cents);
        }
        $this->salary = $this->line($this->courant, '2026-05-28', 250000, 'VIR SEPA EMPLOYEUR EXEMPLE');
        $this->groceries = $this->line($this->courant, '2026-03-07', -4590, 'CARTE EPICERIE EXEMPLE');
    }

    /**
     * The line proposed for each instalment, by number.
     *
     * @return array<int, ?string>
     */
    private function proposals(?Loan $loan = null): array
    {
        return collect(Overview::of($loan ?? $this->loan, CarbonImmutable::today(), proposals: true)['rows'])->mapWithKeys(fn (array $row) => [$row['instalment']->number => $row['proposal']?->id])->all();
    }

    public function test_the_only_line_that_fits_is_proposed_and_nothing_is_applied_alone(): void
    {
        // The first three were taken for exactly 856,07, on the day or a day or two later: each is the only line that fits.
        // 800,00 and 900,00 are not the amount of an instalment; an instalment to come is proposed nothing.
        $expected = [1 => $this->paid[1]->id, 2 => $this->paid[2]->id, 3 => $this->paid[3]->id] + array_fill(4, 9, null);
        $this->assertSame($expected, $this->proposals());
        // Read, never applied: no payment is set against anything.
        $this->assertSame(0, DB::table('loan_instalments')->whereNotNull('transaction_id')->count());
        $this->assertSame(array_fill(1, 5, 'unmatched') + array_fill(6, 7, 'planned'), $this->states($this->loan));

        // A second line of 856,07 five days after the second instalment: two fit, none is proposed, the person chooses.
        $twin = $this->line($this->courant, '2026-03-10', -85607);
        $this->assertSame(array_replace($expected, [2 => null]), $this->proposals());
        // To choose from: the lines of the account 15 days either side of the 5th of March, nearest first — whatever their amount.
        $second = $this->instalment($this->loan, 2);
        $this->assertSame([$this->paid[2]->id, $this->groceries->id, $twin->id], Overview::choices($this->loan, $second)->modelKeys());
        $twin->delete();
        $this->assertSame($expected, $this->proposals());

        // From 7 days before the instalment is due to 10 days after, and no further.
        foreach (['2026-01-29' => true, '2026-01-28' => false, '2026-02-15' => true, '2026-02-16' => false] as $day => $proposed) {
            $this->paid[1]->update(['booked_on' => $day]);
            $this->assertSame($proposed ? $this->paid[1]->id : null, $this->proposals()[1], "A line dated {$day}.");
        }
        // 15 days either side to choose from: the 21st of January is in for the 5th of February, the 20th is out.
        $first = $this->instalment($this->loan, 1);
        $this->paid[1]->update(['booked_on' => '2026-01-21']);
        $this->assertSame([$this->paid[1]->id], Overview::choices($this->loan, $first)->modelKeys());
        $this->paid[1]->update(['booked_on' => '2026-01-20']);
        $this->assertSame([], Overview::choices($this->loan, $first)->modelKeys());
        $this->paid[1]->update(['booked_on' => '2026-02-05']);

        // A line of another account, money received, a line of a confirmed transfer: none of them is proposed or offered.
        $this->line($this->second, '2026-02-06', -85607);
        $this->line($this->courant, '2026-02-06', 85607, 'VIR RECU EXEMPLE');
        Transfer::ofSingleLeg($this->line($this->courant, '2026-02-07', -85607, 'VIR VERS EPARGNE EXEMPLE'), confirmed: true);
        $this->assertSame($expected, $this->proposals());
        $this->assertSame([$this->paid[1]->id], Overview::choices($this->loan, $first)->modelKeys());

        // Two loans of the same instalment on one account: the one line there is fits both, and is proposed to both —
        // set against one, it is no longer proposed to the other.
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $this->assertSame($this->paid[1]->id, $this->proposals($other)[1]);
        $this->loan->match($first, $this->paid[1]);
        $this->assertSame([null, null], [$this->proposals($other)[1], $this->proposals()[1]]);
        $this->assertSame([], Overview::choices($other, $this->instalment($other, 1))->modelKeys());
    }

    public function test_instalments_stand_where_their_payments_put_them(): void
    {
        $register = $this->register();
        foreach ($this->paid as $number => $line) {
            $this->loan->match($this->instalment($this->loan, $number), $line);
        }

        // Paid as planned, paid short, paid with a gap; the seven to come are planned.
        $this->assertSame([1 => 'paid', 2 => 'paid', 3 => 'paid', 4 => 'partial', 5 => 'over'] + array_fill(6, 7, 'planned'), $this->states($this->loan));
        $rows = collect(Overview::of($this->loan, CarbonImmutable::today())['rows'])->keyBy(fn (array $row) => $row['instalment']->number);
        // 800,00 for 856,07 expected: 56,07 short. 900,00 for 856,07: 43,93 over.
        $this->assertSame([[85607, 0], [80000, -5607], [90000, 4393], [null, null]], array_map(fn (int $number) => [$rows[$number]['paid'], $rows[$number]['gap']], [1, 4, 5, 6]));
        $this->assertSame([$this->paid[4]->id, false, 672197 + 82463], [$rows[4]['line']->id, $rows[4]['dormant'], $rows[4]['before']]);

        $figures = $this->figures($this->loan);
        // Really paid: 3 × 856,07 + 800,00 + 900,00 = 4 268,21, every bank line counted. The parts of an instalment
        // count only when its payment covers it: the first three and the fifth — 814,40 + 817,80 + 821,20 + 828,06 =
        // 3 281,46 of principal, 41,67 + 38,27 + 34,87 + 28,01 = 142,82 of interest —, paid 43,93 over what was expected.
        $this->assertSame(['count' => 4, 'principal' => 328146, 'interest' => 14282, 'insurance' => 0, 'fees' => 0, 'cost' => 14282, 'paid' => 426821, 'gap' => 4393, 'sources' => ['computed' => 4, 'imported' => 0, 'manual' => 0]], $figures['matched']);
        // The fourth, paid in part — 800,00 for 856,07 expected —, is told apart: its 824,63 of principal are repaid by nothing.
        $this->assertSame(['count' => 1, 'paid' => 80000, 'expected' => 85607], $figures['partial']);
        // Left to repay, by the payments: 10 000,00 − 3 281,46 = 6 718,54; by the schedule alone, after the fifth instalment: 5 893,91.
        $this->assertSame([671854, 589391, 0, 0], [$figures['outstanding']['cents'], $figures['outstanding']['theoretical'], $figures['overdue'], $figures['deemed']['count']]);
        // The value kept says where it comes from and what it rests on: the payments, splits worked out here — an
        // estimate —, and one instalment due without a payment that counts: the fourth, paid in part.
        $this->assertSame(['payments', true, 1, false, 1000000, 328146], array_values(array_intersect_key($figures['outstanding'], array_flip(['origin', 'estimated', 'missing', 'incoherent', 'base', 'repaid']))));
        $this->assertSame(['2026-07-05', 85607], [$figures['next']['on']->toDateString(), $figures['next']['total']]);
        $first = $this->instalment($this->loan, 1);
        $this->assertSame([$this->paid[1]->id, $this->alice->id, '2026-06-15'], [$first->transaction_id, $first->matched_by, $first->matched_at?->toDateString()]);
        $this->assertSame('échéance n° 1 rapprochée d’un paiement du 05/02/2026 — Alice Martin', $this->history($this->loan)[2]);
        // Setting a payment against an instalment wrote nothing in the register: not a line, not a version.
        $this->assertSame($register, $this->register());

        // The simple way with a gap: the instalment is corrected to tell what the bank took — here 43,93 of fees.
        $this->loan->correct($this->instalment($this->loan, 5), CarbonImmutable::parse('2026-06-05'), 82806, 2801, 0, 4393);
        $this->assertSame([1 => 'paid', 2 => 'paid', 3 => 'paid', 4 => 'partial', 5 => 'paid'] + array_fill(6, 7, 'planned'), $this->states($this->loan));
        $figures = $this->figures($this->loan);
        // No gap is left on the four instalments paid; their cost: 142,82 of interest + 43,93 of fees. The fourth is still 56,07 short.
        $this->assertSame([0, 4393, 14282 + 4393, ['computed' => 3, 'imported' => 0, 'manual' => 1]], [$figures['matched']['gap'], $figures['matched']['fees'], $figures['matched']['cost'], $figures['matched']['sources']]);
        $this->assertSame(['count' => 1, 'paid' => 80000, 'expected' => 85607], $figures['partial']);

        // Taken back: the second instalment waits again, and its 817,80 of principal are no longer taken off.
        $this->loan->unmatch($this->instalment($this->loan, 2));
        $this->assertSame(['unmatched', 3, 671854 + 81780, 589391, 1], [$this->states($this->loan)[2], $this->figures($this->loan)['matched']['count'], $this->figures($this->loan)['outstanding']['cents'], $this->figures($this->loan)['outstanding']['theoretical'], $this->figures($this->loan)['overdue']]);
        $second = $this->instalment($this->loan, 2);
        $this->assertSame([null, null, null], [$second->transaction_id, $second->matched_by, $second->matched_at]);
        $this->assertStringContainsString('échéance n° 2 détachée de son paiement — Alice Martin', implode(' | ', $this->history($this->loan)));
        $this->assertSame('Aucun paiement n’est lié à cette échéance.', $this->refusal(fn () => $this->loan->unmatch($second)));
        $this->assertSame($register, $this->register());
    }

    public function test_an_instalment_paid_in_part_counts_for_none_of_its_parts(): void
    {
        // One cent is taken on the day the first instalment was due, and set against it: 0,01 for 856,07 expected.
        $cent = $this->line($this->courant, '2026-02-05', -1, 'PRLV SEPA CREDIT EXEMPLE REGUL');
        $this->loan->match($this->instalment($this->loan, 1), $cent);
        $this->assertSame('partial', $this->states($this->loan)[1]);

        $figures = $this->figures($this->loan);
        // It was really paid, and counts as such. It counts for nothing of the instalment: none of its 814,40 of principal,
        // none of its 41,67 of interest.
        $this->assertSame(['count' => 0, 'principal' => 0, 'interest' => 0, 'insurance' => 0, 'fees' => 0, 'cost' => 0, 'paid' => 1, 'gap' => 0, 'sources' => ['computed' => 0, 'imported' => 0, 'manual' => 0]], $figures['matched']);
        $this->assertSame(['count' => 1, 'paid' => 1, 'expected' => 85607], $figures['partial']);
        // Left to repay, by the payments: the 10 000,00 borrowed, to the cent; by the schedule alone: 5 893,91. Four instalments
        // wait for a payment; this one has one.
        $this->assertSame([1000000, 589391, 4], [$figures['outstanding']['cents'], $figures['outstanding']['theoretical'], $figures['overdue']]);
        // Nothing was taken off: no estimate enters the value kept. Five instalments are due without a payment that
        // counts — the four that wait and the one paid in part —: the history is incomplete, and it is said.
        $this->assertSame(['payments', false, 5], [$figures['outstanding']['origin'], $figures['outstanding']['estimated'], $figures['outstanding']['missing']]);
        $this->assertSame(['cents' => 1000000, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 1], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0], Overview::outstanding(null, CarbonImmutable::today()));

        // The page tells it apart, with what was paid and what was expected, and takes nothing off what is left to repay.
        $this->page($this->alice, ['detail' => $this->loan->id])
            ->assertSeeInOrder(['Capital restant dû retenu au 15/06/2026', $this->euros('10 000,00'), 'd\'après les paiements', 'Historique incomplet : 5 échéance(s) échue(s) sans paiement qui compte',
                'Capital restant dû d\'après les paiements', $this->euros('10 000,00'), 'Capital emprunté moins le capital de 0 échéance(s) payée(s)', 'Une échéance partiellement payée ne le diminue pas.'], false)
            ->assertSeeInOrder(['Paiements rapprochés', '0 échéance(s) rapprochée(s) d\'un paiement réel qui couvre leur total attendu',
                '1 échéance(s) partiellement payée(s) : '.$this->euros('0,01').' payés', 'pour '.$this->euros('856,07').' attendus — aucune de leurs parts n\'est comptée',
                $this->euros('0,01'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'), 'Réputé payé avant le suivi'], false)
            ->assertSeeInOrder(['partiellement payée', 'payé '.$this->euros('0,01').' pour '.$this->euros('856,07').' attendus : écart de '.$this->euros('-856,06')])
            ->assertDontSee('Écart entre les paiements et le total attendu des échéances payées');

        // One cent short of the total is still a part of it. The total itself pays the instalment, and one cent more pays
        // it with a gap: both repay its 814,40 of principal — 9 185,60 are left.
        foreach ([[-85606, 'partial', 0, 1000000], [-85607, 'paid', 1, 918560], [-85608, 'over', 1, 918560]] as [$cents, $state, $matched, $left]) {
            Transaction::query()->findOrFail($cent->id)->update(['amount_cents' => $cents]);
            $this->assertSame([$state, $matched, $left], [$this->states($this->loan)[1], $this->figures($this->loan)['matched']['count'], $this->figures($this->loan)['outstanding']['cents']], "A payment of {$cents} cents.");
        }
        $this->assertSame([85608, 1, ['count' => 0, 'paid' => 0, 'expected' => 0]], [$this->figures($this->loan)['matched']['paid'], $this->figures($this->loan)['matched']['gap'], $this->figures($this->loan)['partial']]);
    }

    public function test_only_a_real_payment_of_the_account_of_the_loan_pays_an_instalment(): void
    {
        $first = $this->instalment($this->loan, 1);
        $second = $this->instalment($this->loan, 2);
        $this->loan->match($first, $this->paid[1]);

        // One payment for an instalment, one instalment for a payment — of this loan or of another.
        $this->assertSame('Un paiement est déjà lié à cette échéance : détachez-le d’abord.', $this->refusal(fn () => $this->loan->match($first, $this->paid[2])));
        $this->assertStringContainsString('Cette opération paie déjà une échéance', $this->refusal(fn () => $this->loan->match($second, $this->paid[1])));
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $this->assertStringContainsString('Cette opération paie déjà une échéance', $this->refusal(fn () => $other->match($this->instalment($other, 1), $this->paid[1])));
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan->match($this->instalment($other, 2), $this->paid[2])));

        // A line of another account, even of the same person.
        $elsewhere = $this->line($this->second, '2026-03-05', -85607);
        $this->assertStringContainsString('une opération du compte de prélèvement du crédit', $this->refusal(fn () => $this->loan->match($second, $elsewhere)));
        // A line dated after today pays nothing before its day: written on the 25th, read back on the 15th.
        $this->travelTo('2026-06-25 09:00');
        $future = $this->line($this->courant, '2026-06-20', -85607);
        $this->travelTo('2026-06-15 12:00');
        $this->assertSame('Une opération datée après aujourd’hui ne paie rien avant son jour.', $this->refusal(fn () => $this->loan->match($second, $future)));
        $this->assertNotContains($future->id, Overview::choices($this->loan, $this->instalment($this->loan, 5))->modelKeys());
        // Money received, a line of nothing, an adjustment, a line of a confirmed transfer: no payment.
        $adjustment = new Transaction(['amount_cents' => -85607, 'booked_on' => '2026-03-05', 'label' => 'Ajustement de test']);
        $adjustment->account_id = $this->courant->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $transferred = $this->line($this->courant, '2026-03-05', -85607, 'VIR VERS EPARGNE EXEMPLE');
        Transfer::ofSingleLeg($transferred, confirmed: true);
        foreach ([$this->salary, $this->line($this->courant, '2026-03-05', 0, 'Zéro'), $adjustment, $transferred] as $line) {
            $this->assertStringContainsString('une sortie d’argent ordinaire', $this->refusal(fn () => $this->loan->match($second, $line)));
        }
        // A removed line is not there; neither is a line the person acting does not see.
        $removed = $this->line($this->courant, '2026-03-05', -85607);
        $removed->delete();
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan->match($second, $removed)));
        $this->actingAs($this->bob);
        $hidden = $this->line($this->bobCourant, '2026-03-05', -85607);
        $this->actingAs($this->alice);
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan->match($second, $hidden)));
        $this->assertNull($this->instalment($this->loan, 2)->transaction_id);

        // A transfer that is only supposed leaves its line ordinary: it pays.
        $supposed = $this->line($this->courant, '2026-03-05', -85607, 'PRLV SUPPOSE VIREMENT EXEMPLE');
        Transfer::ofSingleLeg($supposed, confirmed: false);
        $this->loan->match($second, $supposed);
        $this->assertSame('paid', $this->states($this->loan)[2]);

        // On a joint account, either member sets a payment of the joint account — not one of their own account.
        $joint = $this->loan($this->joint, ['name' => 'Prêt commun']);
        $taken = $this->line($this->joint, '2026-02-05', -85607);
        $this->actingAs($this->bob);
        $own = $this->line($this->bobCourant, '2026-02-05', -85607);
        $this->assertStringContainsString('une opération du compte de prélèvement du crédit', $this->refusal(fn () => $joint->match($this->instalment($joint, 1), $own)));
        $joint->match($this->instalment($joint, 1), $taken);
        $this->assertSame($this->bob->id, $this->instalment($joint, 1)->matched_by);
        $this->assertStringContainsString('rapprochée d’un paiement du 05/02/2026 — Bob Martin', implode(' | ', $this->history($joint)));
        // Somebody of another household reaches neither the loan nor its instalments.
        $this->actingAs($this->carol);
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $joint->unmatch($this->instalment($joint, 1))));
        $this->assertSame($taken->id, $this->instalment($joint, 1)->transaction_id);
    }

    public function test_a_line_that_stops_being_a_payment_pays_nothing_while_that_lasts(): void
    {
        $first = $this->instalment($this->loan, 1);
        $this->loan->match($first, $this->paid[1]);
        $line = Transaction::query()->findOrFail($this->paid[1]->id);
        $read = function (): array {
            $row = Overview::of($this->loan, CarbonImmutable::today())['rows'][0];

            return [$row['state'], $row['dormant'], $row['paid'], $this->figures($this->loan)['outstanding']['cents']];
        };
        $this->assertSame(['paid', false, 85607, 918560], $read());

        // Removed: nothing refuses it; the instalment waits again, the link stays, and holds again once the line is back.
        $line->delete();
        $this->assertSame(['unmatched', true, null, 1000000], $read());
        $this->assertSame($line->id, $this->instalment($this->loan, 1)->transaction_id);
        $line->restore();
        $this->assertSame(['paid', false, 85607, 918560], $read());

        // Moved to another account of the same person, and back.
        $line->account_id = $this->second->id;
        $line->save();
        $this->assertSame(['unmatched', true, null, 1000000], $read());
        $line->account_id = $this->courant->id;
        $line->save();
        $this->assertSame(['paid', false, 85607, 918560], $read());

        // Corrected: 800,00 is a part of it, which repays no principal for sure; money received is no payment at all.
        $line->update(['amount_cents' => -80000]);
        $this->assertSame(['partial', false, 80000, 1000000], $read());
        $line->update(['amount_cents' => 80000]);
        $this->assertSame(['unmatched', true, null, 1000000], $read());
        $line->update(['amount_cents' => -85607]);
        // Declared as a transfer that is certain, then not.
        $transfer = Transfer::ofSingleLeg($line, confirmed: true);
        $this->assertSame(['unmatched', true, null, 1000000], $read());
        $transfer->dissolve();
        $this->assertSame(['paid', false, 85607, 918560], $read());

        // While the link sleeps, the instalment takes no other payment and the line pays no other instalment: it is detached first.
        $line->delete();
        $this->assertSame('Un paiement est déjà lié à cette échéance : détachez-le d’abord.', $this->refusal(fn () => $this->loan->match($first, $this->paid[2])));
        $this->assertNull($this->proposals()[1]);
        $this->loan->unmatch($first);
        $this->loan->match($first, $this->paid[2]);
        $this->assertSame(['paid', false, 85607, 918560], $read());
        // Nothing of all this was written on the line by the loan: its versions are those of its own changes.
        $this->assertSame(['created', 'deleted', 'restored', 'updated', 'updated', 'updated', 'updated', 'updated', 'deleted'], DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->pluck('action')->all());
    }
}
