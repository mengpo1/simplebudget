<?php

namespace Tests\Feature\Loans;

use App\Livewire\Dashboard;
use App\Loans\Overview;
use App\Models\Loan;
use App\Models\LoanObservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * What a lender said was left to repay, entered by a person (AD-024, B): an amount and its day,
 * several for a loan, each corrected and removed, each decision kept with its author. It writes no
 * line of the register. It follows its loan: on a private account it is its owner's alone, on a
 * joint account the members read it and decide about it, each in their name.
 *
 * The loan is the one of LoanCase, read on Monday 15 June 2026: its first three instalments are
 * paid on the day they were due — 5 February, 5 March, 5 April —, the fourth and the fifth wait.
 * Expected amounts are worked out by hand from LoanCase::SCHEDULE: 814,40 · 817,80 · 821,20 of
 * principal, so 7 546,60 left by the payments.
 */
class LoanObservationTest extends LoanCase
{
    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loan = $this->loan();
        foreach ([1, 2, 3] as $number) {
            $this->loan->match($this->instalment($this->loan, $number), $this->line($this->courant, self::DUE[$number], -85607));
        }
    }

    /** Everything the database holds of loans and of their observations: to see that a refusal wrote nothing. */
    private function stored(): string
    {
        return DB::table('loans')->orderBy('id')->get()->toJson().DB::table('loan_observations')->orderBy('id')->get()->toJson();
    }

    /**
     * The observations the database holds, oldest first: loan, day, amount, who entered it.
     *
     * @return list<array{string, string, int, int}>
     */
    private function observations(): array
    {
        return DB::table('loan_observations')->orderBy('observed_on')->get()->map(fn (object $row) => [$row->loan_id, $row->observed_on, $row->principal_cents, $row->created_by])->all();
    }

    /**
     * The value kept on a day, in short: its amount, where it comes from, the day observed, whether
     * it is an estimate, and how many instalments due have no payment that counts.
     *
     * @return array{?int, string, ?string, bool, int}
     */
    private function kept(Loan $loan, string $on = '2026-06-15'): array
    {
        $value = $this->outstanding($loan, $on);

        return [$value['cents'], $value['origin'], $value['observed_on'], $value['estimated'], $value['missing']];
    }

    public function test_an_observation_is_entered_corrected_and_removed_and_each_decision_keeps_its_name(): void
    {
        $register = $this->register();
        $decisions = count($this->history($this->loan));
        // Without any: by the payments — 10 000,00 − 814,40 − 817,80 − 821,20 = 7 546,60 —, two instalments waiting.
        $this->assertSame([754660, 'payments', null, true, 2], $this->kept($this->loan));

        // 7 600,00 at the end of the 31st of March: the payment of the 5th of April is taken off — 7 600,00 − 821,20 = 6 778,80.
        $first = $this->loan->addObservation(CarbonImmutable::parse('2026-03-31'), 760000);
        $this->assertSame([[$this->loan->id, '2026-03-31', 760000, $this->alice->id]], $this->observations());
        $this->assertSame([677880, 'updated', '2026-03-31', true, 2], $this->kept($this->loan));

        // Corrected — 7 650,00 on the same day: 7 650,00 − 821,20 = 6 828,80.
        $this->loan->correctObservation($first, CarbonImmutable::parse('2026-03-31'), 765000);
        $this->assertSame([682880, 'updated', '2026-03-31', true, 2], $this->kept($this->loan));
        // Corrected again, its day too — 6 800,00 at the end of the 10th of April: the payment of the 5th is in that
        // amount already, and nothing is taken off. It is still the one observation of the loan.
        $this->loan->correctObservation($first, CarbonImmutable::parse('2026-04-10'), 680000);
        $this->assertSame([680000, 'observed', '2026-04-10', false, 2], $this->kept($this->loan));
        $this->assertSame([[$this->loan->id, '2026-04-10', 680000, $this->alice->id]], $this->observations());
        // Saved as it is: nothing is written, and the history says nothing more.
        $stored = $this->stored();
        $this->loan->correctObservation($first, CarbonImmutable::parse('2026-04-10'), 680000);
        $this->assertSame($stored, $this->stored());

        // Zero is an amount: the lender says the loan is repaid at the end of the 10th of June. Nothing is left — and
        // that is a value, not figures that do not hold together. The day before, the first observation still holds.
        $second = $this->loan->addObservation(CarbonImmutable::parse('2026-06-10'), 0);
        $this->assertSame([0, 'observed', '2026-06-10', false, 0], $this->kept($this->loan));
        $this->assertFalse($this->outstanding($this->loan, '2026-06-15')['incoherent']);
        $this->assertSame([680000, 'observed', '2026-04-10', false, 2], $this->kept($this->loan, '2026-06-09'));
        $this->assertSame([[$this->loan->id, '2026-04-10', 680000, $this->alice->id], [$this->loan->id, '2026-06-10', 0, $this->alice->id]], $this->observations());

        // Removed: the value is the one of the observation before; that one removed too: the one by the payments.
        $this->loan->removeObservation($second);
        $this->assertSame([680000, 'observed', '2026-04-10', false, 2], $this->kept($this->loan));
        $this->loan->removeObservation($first);
        $this->assertSame([754660, 'payments', null, true, 2], $this->kept($this->loan));
        $this->assertSame([], $this->observations());

        // Every decision is in the history of the loan: what was said before and after, by whom, and when.
        $this->assertSame([
            'constat saisi : '.$this->euros('7 600,00').' au 31/03/2026 — Alice Martin',
            'constat corrigé : '.$this->euros('7 600,00').' au 31/03/2026 devient '.$this->euros('7 650,00').' au 31/03/2026 — Alice Martin',
            'constat corrigé : '.$this->euros('7 650,00').' au 31/03/2026 devient '.$this->euros('6 800,00').' au 10/04/2026 — Alice Martin',
            'constat saisi : '.$this->euros('0,00').' au 10/06/2026 — Alice Martin',
            'constat retiré : '.$this->euros('0,00').' au 10/06/2026 — Alice Martin',
            'constat retiré : '.$this->euros('6 800,00').' au 10/04/2026 — Alice Martin',
        ], array_slice($this->history($this->loan), $decisions));
        foreach (array_slice($this->loan->refresh()->history, $decisions) as $entry) {
            $this->assertSame([$this->alice->id, '2026-06-15'], [$entry['by'], CarbonImmutable::parse($entry['at'])->toDateString()]);
        }
        // An observation is no line of the register, and makes none.
        $this->assertSame($register, $this->register());
    }

    public function test_what_is_no_observation_is_refused_and_nothing_is_written(): void
    {
        $day = fn (string $on): CarbonImmutable => CarbonImmutable::parse($on);
        // The bounds themselves are accepted: the day the loan was taken, today, zero, and the largest amount of a loan.
        $this->loan->addObservation($day('2026-01-05'), Loan::MAX_CENTS);
        $this->loan->addObservation($day('2026-06-15'), 0);
        $held = $this->loan->addObservation($day('2026-03-31'), 760000);
        $other = $this->loan($this->second, ['name' => 'Autre prêt', 'started_on' => '2026-03-01', 'first_due_on' => '2026-04-01']);
        // The same day is free on another loan: an observation is of its loan.
        $theirs = $other->addObservation($day('2026-03-31'), 500000);
        // The day a loan was taken is corrected up to the day of its first observation, the bound itself included.
        $other->amend($this->terms(['name' => 'Autre prêt', 'started_on' => '2026-03-31', 'first_due_on' => '2026-04-01']));
        $stored = $this->stored();
        $register = $this->register();

        $amount = 'Un capital restant dû constaté est positif ou nul, et de '.$this->euros('100 000 000 000,00').' au plus.';
        $future = 'Un constat porte sur aujourd’hui au plus tard : ce qui sera dû un jour à venir ne se constate pas.';
        $taken = 'Un constat existe déjà au 31/03/2026 : corrigez-le, ou retirez-le d’abord.';
        foreach ([
            // A debt is no negative amount, and no amount beyond what a loan may be.
            [$amount, fn () => $this->loan->addObservation($day('2026-04-30'), -1)],
            [$amount, fn () => $this->loan->addObservation($day('2026-04-30'), Loan::MAX_CENTS + 1)],
            [$amount, fn () => $this->loan->correctObservation($held, $day('2026-03-31'), -760000)],
            // What will be owed on a day to come is not observed: tomorrow is refused.
            [$future, fn () => $this->loan->addObservation($day('2026-06-16'), 100)],
            [$future, fn () => $this->loan->correctObservation($held, $day('2027-01-05'), 760000)],
            // Before the loan was taken there is no loan — each loan by its own day.
            ['Un constat ne précède pas la date du prêt (05/01/2026).', fn () => $this->loan->addObservation($day('2026-01-04'), 100)],
            ['Un constat ne précède pas la date du prêt (05/01/2026).', fn () => $this->loan->correctObservation($held, $day('2025-12-31'), 760000)],
            ['Un constat ne précède pas la date du prêt (31/03/2026).', fn () => $other->addObservation($day('2026-03-30'), 100)],
            // And the day a loan was taken never comes after what was observed of it.
            [$started = 'La date du prêt ne suit pas un constat déjà saisi (05/01/2026) : corrigez ou retirez d’abord ce constat.', fn () => $this->loan->amend($this->terms(['started_on' => '2026-01-06']))],
            ['La date du prêt ne suit pas un constat déjà saisi (31/03/2026) : corrigez ou retirez d’abord ce constat.', fn () => $other->amend($this->terms(['name' => 'Autre prêt', 'started_on' => '2026-04-01', 'first_due_on' => '2026-04-01']))],
            // One observation for a day: a second is refused, and so is one moved onto the day of another.
            [$taken, fn () => $this->loan->addObservation($day('2026-03-31'), 100)],
            ['Un constat existe déjà au 15/06/2026 : corrigez-le, ou retirez-le d’abord.', fn () => $this->loan->correctObservation($held, $day('2026-06-15'), 760000)],
            // The observation of another loan is none of this one, whoever owns both.
            [Loan::NOT_FOUND, fn () => $this->loan->correctObservation($theirs, $day('2026-04-30'), 1)],
            [Loan::NOT_FOUND, fn () => $this->loan->removeObservation($theirs)],
            [Loan::NOT_FOUND, fn () => $other->removeObservation($held)],
        ] as [$expected, $write]) {
            $this->assertSame($expected, $this->refusal($write));
        }
        $this->assertSame($stored, $this->stored());

        // From the page: each refusal is said on the field it is about, or as the rule of the loans, and what was typed stays.
        $page = fn () => $this->page($this->alice, ['detail' => $this->loan->id]);
        $typed = fn (mixed $on, mixed $principal) => $page()->set('observation.on', $on)->set('observation.principal', $principal)->call('saveObservation', $this->loan->id);
        $typed('2026-06-16', '100')->assertHasErrors('observation.on')->assertSee($future)->assertSet('observation.principal', '100');
        foreach (['', '31/03/2026', '2026-02-30', 'hier', ['2026-04-30']] as $unreadable) {
            $typed($unreadable, '100')->assertHasErrors('observation.on')->assertHasNoErrors('observation.principal')->assertSee('Indiquez la date du constat.');
        }
        foreach (['', '   ', ['100']] as $missing) {
            $typed('2026-04-30', $missing)->assertHasErrors('observation.principal')->assertHasNoErrors('observation.on')->assertSee('Indiquez le capital restant dû constaté.');
        }
        foreach (['douze', '1,234', '1 00', '1e3', '12 %'] as $unreadable) {
            $typed('2026-04-30', $unreadable)->assertHasErrors('observation.principal')->assertSee('Montant invalide : chiffres et deux décimales au plus, par exemple 1 234,56.');
        }
        $typed('2026-04-30', '-5')->assertHasErrors('loans')->assertSee($amount)->assertSet('observation.principal', '-5')->assertSet('observation.on', '2026-04-30');
        $typed('2026-01-04', '100')->assertHasErrors('loans')->assertSee('Un constat ne précède pas la date du prêt (05/01/2026).');
        $typed('2026-03-31', '100')->assertHasErrors('loans')->assertSee($taken);
        $page()->call('startEditing', $this->loan->id)->set('form.started_on', '2026-01-06')->call('save')->assertHasErrors('loans')->assertSee($started)->assertSet('editing', $this->loan->id);
        // Correcting: the same refusals, and the observation corrected stays the one being corrected.
        $page()->call('startObserving', $held->id)->set('observation.on', '2026-06-15')->call('saveObservation', $this->loan->id)
            ->assertHasErrors('loans')->assertSee('Un constat existe déjà au 15/06/2026 : corrigez-le, ou retirez-le d’abord.')->assertSet('observingId', $held->id);
        // An identifier that names no observation of this loan: not found — the one of another loan included.
        $page()->set('observingId', $theirs->id)->set('observation.on', '2026-04-30')->set('observation.principal', '1')->call('saveObservation', $this->loan->id)->assertNotFound();
        $page()->set('observingId', 'aucun')->set('observation.on', '2026-04-30')->set('observation.principal', '1')->call('saveObservation', $this->loan->id)->assertNotFound();
        foreach ([['startObserving', 'aucun'], ['startObserving', (string) Str::uuid()], ['removeObservation', (string) Str::uuid()], ['saveObservation', (string) Str::uuid()], ['saveObservation', '']] as [$action, $id]) {
            $page()->call($action, $id)->assertNotFound();
        }

        // Nothing of all that was written: neither an observation, nor a decision, nor a line.
        $this->assertSame([$stored, $register], [$this->stored(), $this->register()]);
    }

    public function test_observations_are_entered_corrected_and_removed_from_the_page(): void
    {
        $register = $this->register();
        $plain = fn (string $amount): string => str_replace(' ', "\u{202F}", $amount);
        // The page says what an observation is, and that none is entered yet.
        $page = $this->page($this->alice, ['detail' => $this->loan->id])->assertSeeInOrder([
            'Capital restant dû retenu au 15/06/2026', $this->euros('7 546,60'), 'd\'après les paiements', 'Dernier constat', 'aucun', 'Aucun capital restant dû n\'a été saisi d\'après un document du prêteur.',
            'Constats du capital restant dû', 'Un constat est le capital restant dû à la fin du jour indiqué, tel que le donne un document du prêteur',
            'la valeur retenue part du dernier constat et n\'en déduit que le capital des échéances dont le paiement est daté par la banque après lui',
            'Un constat ne crée aucune opération et ne change aucun total',
            'Aucun constat n\'est saisi pour ce crédit.', 'Date du constat', 'Capital restant dû à la fin de ce jour', 'Ajouter le constat', 'Payé, remboursé, coût',
        ], false)->assertDontSee('Enregistrer la correction')->assertDontSee('Corriger le constat');

        // Entered: 7 600,00 at the end of the 31st of March. The value kept starts from it — 7 600,00 − 821,20 = 6 778,80.
        $page->set('observation.on', '2026-03-31')->set('observation.principal', '7 600,00')->call('saveObservation', $this->loan->id)->assertHasNoErrors()
            ->assertSee('Constat enregistré : '.$this->euros('7 600,00').' de capital restant dû à la fin du 31/03/2026. Seuls les paiements que la banque date après ce jour en sont déduits. Aucune opération n’est créée, et aucun total ne change.')
            ->assertSet('observation', ['on' => '', 'principal' => ''])->assertSet('observingId', '')
            ->assertSeeInOrder([
                'Vos crédits', 'Prêt auto', $this->euros('6 778,80'), 'actualisé depuis le constat du 31/03/2026', $this->euros('5 893,91'), $this->euros('7 546,60'), $this->euros('7 600,00'), 'le 31/03/2026',
                'Capital restant dû retenu au 15/06/2026', $this->euros('6 778,80'),
                'actualisé depuis le constat du 31/03/2026', ': '.$this->euros('7 600,00').' constatés, moins '.$this->euros('821,20').' de capital remboursé par les paiements datés après ce jour',
                'Estimation : une ventilation calculée ou une échéance réputée payée entre dans ce calcul.',
                'Historique incomplet : 2 échéance(s) échue(s) depuis ce constat sans paiement qui compte — la dette est peut-être surestimée.',
                'Capital restant dû théorique au 15/06/2026', $this->euros('5 893,91'), 'Capital restant dû d\'après les paiements', $this->euros('7 546,60'),
                'Dernier constat', $this->euros('7 600,00'), 'Capital restant dû constaté à la fin du 31/03/2026, d\'après le prêteur.',
                'Date du constat', 'Capital restant dû constaté', 'Saisi par', '31/03/2026', $this->euros('7 600,00'), 'Alice Martin', 'Corriger le constat', 'Retirer', 'Ajouter le constat',
                'Décisions', 'constat saisi : '.$this->euros('7 600,00').' au 31/03/2026, par Alice Martin',
            ], false)->assertDontSee('Aucun constat n\'est saisi pour ce crédit.', false);
        $first = LoanObservation::query()->sole();
        $this->assertSame([[$this->loan->id, '2026-03-31', 760000, $this->alice->id]], $this->observations());

        // Corrected: the form takes what the observation says; given up, it is blank again and nothing has changed.
        $page->call('startObserving', $first->id)->assertSet('observingId', $first->id)->assertSet('observation', ['on' => '2026-03-31', 'principal' => $plain('7 600,00')])
            ->assertSeeInOrder(['Date du constat', 'Enregistrer la correction', 'Annuler', 'Payé, remboursé, coût'])->assertDontSee('Ajouter le constat')
            ->call('cancel')->assertSet('observingId', '')->assertSet('observation', ['on' => '', 'principal' => ''])->assertSee('Ajouter le constat')->assertDontSee('Enregistrer la correction');
        $this->assertSame([[$this->loan->id, '2026-03-31', 760000, $this->alice->id]], $this->observations());
        // Corrected for good — 7 650,00: 7 650,00 − 821,20 = 6 828,80. Still one observation, and both amounts in the decisions.
        $page->call('startObserving', $first->id)->set('observation.principal', '7650')->call('saveObservation', $this->loan->id)->assertHasNoErrors()
            ->assertSee('Constat corrigé : '.$this->euros('7 650,00').' de capital restant dû à la fin du 31/03/2026.')
            ->assertSet('observingId', '')->assertSet('observation', ['on' => '', 'principal' => ''])
            ->assertSeeInOrder([
                'Capital restant dû retenu au 15/06/2026', $this->euros('6 828,80'), 'actualisé depuis le constat du 31/03/2026', ': '.$this->euros('7 650,00').' constatés, moins '.$this->euros('821,20').' de capital remboursé',
                'Décisions', 'constat saisi : '.$this->euros('7 600,00').' au 31/03/2026, par Alice Martin',
                'constat corrigé : '.$this->euros('7 600,00').' au 31/03/2026 devient '.$this->euros('7 650,00').' au 31/03/2026, par Alice Martin',
            ]);
        $this->assertSame([[$this->loan->id, '2026-03-31', 765000, $this->alice->id]], $this->observations());

        // A second one, of today: 6 700,00. It is the last, and nothing is dated after it: the value kept is what was
        // observed, as it is — no estimate, and no instalment due since. Both are listed, the latest first.
        $page->set('observation.on', '2026-06-15')->set('observation.principal', '6700')->call('saveObservation', $this->loan->id)->assertHasNoErrors()
            ->assertSeeInOrder([
                'Vos crédits', 'Prêt auto', $this->euros('6 700,00'), 'constaté le 15/06/2026', $this->euros('6 700,00'), 'le 15/06/2026',
                'Capital restant dû retenu au 15/06/2026', $this->euros('6 700,00'), 'constaté le 15/06/2026', 'Capital restant dû théorique au 15/06/2026',
                'Dernier constat', $this->euros('6 700,00'), 'Capital restant dû constaté à la fin du 15/06/2026, d\'après le prêteur.',
                'Date du constat', '15/06/2026', $this->euros('6 700,00'), 'Alice Martin', '31/03/2026', $this->euros('7 650,00'), 'Alice Martin', 'Ajouter le constat',
            ], false);
        $kept = Str::between($page->html(), 'Capital restant dû retenu au 15/06/2026', 'Capital restant dû théorique au 15/06/2026');
        $this->assertStringNotContainsString('Estimation', $kept);
        $this->assertStringNotContainsString('Historique incomplet', $kept);
        $this->assertStringNotContainsString('actualisé', $kept);
        $second = LoanObservation::query()->where('observed_on', '2026-06-15')->sole();

        // Removed: the value is read again from the first observation, and what the second said stays in the decisions.
        $page->call('removeObservation', $second->id)->assertHasNoErrors()
            ->assertSee('Constat du 15/06/2026 retiré : le capital restant dû est relu sans lui. Ce qu’il disait reste dans les décisions du crédit.')
            ->assertSeeInOrder([
                'Capital restant dû retenu au 15/06/2026', $this->euros('6 828,80'), 'actualisé depuis le constat du 31/03/2026',
                'Dernier constat', $this->euros('7 650,00'), 'Date du constat', '31/03/2026', $this->euros('7 650,00'), 'Ajouter le constat',
                'Décisions', 'constat saisi : '.$this->euros('6 700,00').' au 15/06/2026, par Alice Martin', 'constat retiré : '.$this->euros('6 700,00').' au 15/06/2026, par Alice Martin',
            ]);
        $this->assertSame([[$this->loan->id, '2026-03-31', 765000, $this->alice->id]], $this->observations());
        $list = Str::between($page->html(), '<th>Date du constat</th>', 'Ajouter le constat');
        $this->assertStringNotContainsString('15/06/2026', $list);
        $this->assertStringNotContainsString($this->euros('6 700,00'), $list);
        // The home page reads the same value: 6 828,80, updated from an observation.
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('6 828,80'), 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :', '0 constatée(s), 1 actualisée(s) depuis un constat,'], false);

        // The first removed too: by the payments again, and no observation is listed.
        $page->call('removeObservation', $first->id)->assertHasNoErrors()->assertSeeInOrder(['Capital restant dû retenu au 15/06/2026', $this->euros('7 546,60'), 'd\'après les paiements', 'Dernier constat', 'aucun', 'Aucun constat n\'est saisi pour ce crédit.'], false);
        $this->assertSame([], $this->observations());
        // Nothing of all that wrote, changed or removed a line of the register.
        $this->assertSame($register, $this->register());
    }

    public function test_the_observations_of_a_loan_on_a_private_account_are_its_owners_alone(): void
    {
        // 7 612,34 at the end of the 31st of March on Alice's own loan: 7 612,34 − 821,20 = 6 791,14 today. And 9 100,00
        // at the end of the 10th of March on the loan of the joint account, which has no payment set.
        $secret = $this->loan->addObservation(CarbonImmutable::parse('2026-03-31'), 761234);
        $shared = $this->loan($this->joint, ['name' => 'Prêt commun']);
        $common = $shared->addObservation(CarbonImmutable::parse('2026-03-10'), 910000);
        $stored = $this->stored();
        $register = $this->register();
        $today = CarbonImmutable::today();
        // What would give it away: the amount observed, the value worked out from it, its day in the decisions, its identifier.
        $secrets = [$this->euros('7 612,34'), $this->euros('6 791,14'), 'constat saisi : '.$this->euros('7 612,34'), 'constat du 31/03/2026', $secret->id];
        $shown = $this->page($this->alice, ['detail' => $this->loan->id])->assertSee('Constats du capital restant dû')->assertSee('Date du constat');
        foreach ($secrets as $text) {
            $shown->assertSee($text);
        }
        // Alice reads both: 6 791,14 + 9 100,00 = 15 891,14 — one updated from an observation, one as it was observed.
        $this->assertSame(['cents' => 1589114, 'count' => 2, 'origins' => ['observed' => 1, 'updated' => 1, 'payments' => 0], 'estimated' => 1, 'incomplete' => 2, 'incoherent' => 0], Overview::outstanding(null, $today));
        // Her home page says so; what it says of her own loan is what nobody else may read: the sum, and that one value is an estimate.
        $total = [$this->euros('15 891,14'), 'Estimation pour', '1 actualisée(s) depuis un constat'];
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $total[0], '1 constatée(s), '.$total[2], $total[1].' 1 d\'entre eux'], false);

        $inHousehold = User::factory()->admin()->inHousehold($this->household)->create(['name' => 'Eve Admin']);
        foreach ([$this->bob, $this->carol, $this->admin, $inHousehold] as $other) {
            $this->actingAs($other);
            $seesJoint = $other->household_id === $this->household->id;
            // Nothing is read of it: neither by its identifier, nor by its loan, nor through the loan held in hand.
            $this->assertSame([null, 0, 0, $seesJoint ? [$common->id] : []], [
                LoanObservation::query()->find($secret->id), LoanObservation::query()->where('loan_id', $this->loan->id)->count(), $this->loan->observations()->count(), LoanObservation::query()->pluck('id')->all(),
            ]);
            $this->assertSame([[], 0], [Overview::read($this->loan, $today)['rows'], Overview::read($this->loan, $today)['observations']->count()]);
            // What is left to repay, for them: the joint loan as it was observed — three instalments due since —, or nothing.
            $theirs = $seesJoint
                ? ['cents' => 910000, 'count' => 1, 'origins' => ['observed' => 1, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0]
                : ['cents' => 0, 'count' => 0, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 0];
            $this->assertSame($theirs, Overview::outstanding(null, $today));
            $home = Livewire::actingAs($other)->test(Dashboard::class);
            // The administrator has no account: the home page gives them no figure at all.
            $other->is($this->admin) ? $home->assertDontSee('Capital restant dû') : $this->assertSame($theirs, $home->viewData('loans'));

            // No page says a word of it, opened on the loan or not.
            foreach ([$this->page($other), $this->page($other, ['detail' => $this->loan->id]), $home, Livewire::actingAs($other)->withQueryParams(['comptes' => $this->courant->id])->test(Dashboard::class)] as $page) {
                foreach ([...$secrets, ...$total] as $text) {
                    $page->assertDontSee($text);
                }
            }
            $this->page($other, ['detail' => $this->loan->id])->assertDontSee('Constats du capital restant dû')->assertDontSee('Date du constat');
            if ($seesJoint) {
                // The observation of the joint loan is read by its members — and that one only.
                $this->page($other, ['detail' => $shared->id])->assertSeeInOrder(['Constats du capital restant dû', 'Date du constat', '10/03/2026', $this->euros('9 100,00'), 'Alice Martin', 'Ajouter le constat'])
                    ->assertDontSee('31/03/2026')->assertDontSee($this->euros('7 612,34'));
            }

            // Every action, with the identifiers of the loan and of its observation: not found — forged state included.
            $form = fn (array $query = []) => $this->page($other, $query)->set('observation.on', '2026-04-30')->set('observation.principal', '1');
            $this->page($other)->call('startObserving', $secret->id)->assertNotFound();
            $this->page($other)->call('removeObservation', $secret->id)->assertNotFound();
            $this->page($other)->call('saveObservation', $this->loan->id)->assertNotFound();
            $form()->call('saveObservation', $this->loan->id)->assertNotFound();
            $form()->set('openId', $this->loan->id)->call('saveObservation', $this->loan->id)->assertNotFound();
            $form()->set('observingId', $secret->id)->call('saveObservation', $this->loan->id)->assertNotFound();
            if ($seesJoint) {
                // An observation they do not see, said to be one of the loan they see: not found, and nothing is entered in its place.
                $form(['detail' => $shared->id])->set('observingId', $secret->id)->call('saveObservation', $shared->id)->assertNotFound();
            }

            // And the rules themselves answer "not found", whoever calls them and whatever loan it is asked through.
            $this->actingAs($other);
            $writes = [
                fn () => $this->loan->addObservation(CarbonImmutable::parse('2026-04-30'), 1),
                fn () => $this->loan->correctObservation($secret, CarbonImmutable::parse('2026-04-30'), 1),
                fn () => $this->loan->removeObservation($secret),
                fn () => $shared->correctObservation($secret, CarbonImmutable::parse('2026-04-30'), 1),
                fn () => $shared->removeObservation($secret),
            ];
            foreach ($writes as $write) {
                $this->assertSame(Loan::NOT_FOUND, $this->refusal($write));
            }
        }

        // Nothing was written by any of them, and Alice reads her observation as she left it.
        $this->assertSame([$stored, $register], [$this->stored(), $this->register()]);
        $this->actingAs($this->alice);
        $this->assertSame([679114, 'updated', '2026-03-31', true, 2], $this->kept($this->loan));
        $this->assertSame([$secret->id, $common->id], LoanObservation::query()->orderByDesc('observed_on')->pluck('id')->all());

        // Without anybody signed in, nothing is read and nothing is written.
        $this->app['auth']->forgetGuards();
        $this->assertSame([0, 0], [LoanObservation::query()->count(), $this->loan->observations()->count()]);
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan->addObservation(CarbonImmutable::parse('2026-04-30'), 1)));
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->loan->removeObservation($secret)));
        $this->assertSame($stored, $this->stored());
    }

    public function test_the_observations_of_a_loan_on_a_joint_account_are_read_and_decided_by_its_members_each_in_their_name(): void
    {
        $secret = $this->loan->addObservation(CarbonImmutable::parse('2026-03-31'), 761234);
        $shared = $this->loan($this->joint, ['name' => 'Prêt commun']);
        $hers = $shared->addObservation(CarbonImmutable::parse('2026-03-10'), 910000);

        // Bob reads the observation Alice entered on the joint loan, with her name — and nothing of the one on her own loan.
        $this->actingAs($this->bob);
        $this->assertSame([$hers->id], LoanObservation::query()->pluck('id')->all());
        $page = $this->page($this->bob, ['detail' => $shared->id])
            ->assertSeeInOrder(['Constats du capital restant dû', 'Date du constat', '10/03/2026', $this->euros('9 100,00'), 'Alice Martin', 'Ajouter le constat', 'constat saisi : '.$this->euros('9 100,00').' au 10/03/2026, par Alice Martin'])
            ->assertDontSee($this->euros('7 612,34'))->assertDontSee($secret->id);
        // He enters one of his own — 8 400,00 at the end of the 20th of May — and corrects hers to 9 150,00: each in his name.
        $page->set('observation.on', '2026-05-20')->set('observation.principal', '8 400')->call('saveObservation', $shared->id)->assertHasNoErrors()
            ->call('startObserving', $hers->id)->set('observation.principal', '9 150')->call('saveObservation', $shared->id)->assertHasNoErrors()
            ->assertSeeInOrder([
                'Date du constat', '20/05/2026', $this->euros('8 400,00'), 'Bob Martin', '10/03/2026', $this->euros('9 150,00'), 'Alice Martin', 'Ajouter le constat',
                'constat saisi : '.$this->euros('9 100,00').' au 10/03/2026, par Alice Martin', 'constat saisi : '.$this->euros('8 400,00').' au 20/05/2026, par Bob Martin',
                'constat corrigé : '.$this->euros('9 100,00').' au 10/03/2026 devient '.$this->euros('9 150,00').' au 10/03/2026, par Bob Martin',
            ]);
        // Who entered an observation stays who entered it; who corrected it is named in the decisions.
        $this->assertSame([[$shared->id, '2026-03-10', 915000, $this->alice->id], [$this->loan->id, '2026-03-31', 761234, $this->alice->id], [$shared->id, '2026-05-20', 840000, $this->bob->id]], $this->observations());
        // 8 400,00 as observed on the 20th of May; the instalment of the 5th of June has no payment.
        $his = $this->outstanding($shared, '2026-06-15');
        $this->assertSame([840000, 'observed', '2026-05-20', false, 1], $this->kept($shared));
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('8 400,00'), 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :', '1 constatée(s), 0 actualisée(s) depuis un constat,'], false);

        // Alice reads the same value and what Bob decided, with his name; she takes his observation back, in her name.
        $this->actingAs($this->alice);
        $this->assertSame($his, $this->outstanding($shared, '2026-06-15'));
        $mine = LoanObservation::query()->where('loan_id', $shared->id)->where('observed_on', '2026-05-20')->sole();
        $this->assertSame([$this->bob->id, 'Bob Martin'], [$mine->created_by, $mine->author?->name]);
        $this->page($this->alice, ['detail' => $shared->id])
            ->assertSeeInOrder(['Date du constat', '20/05/2026', $this->euros('8 400,00'), 'Bob Martin', '10/03/2026', $this->euros('9 150,00'), 'Alice Martin', 'Ajouter le constat'])
            ->call('removeObservation', $mine->id)->assertHasNoErrors()
            ->assertSeeInOrder(['Capital restant dû retenu au 15/06/2026', $this->euros('9 150,00'), 'constaté le 10/03/2026', 'Historique incomplet : 3 échéance(s) échue(s) depuis ce constat sans paiement qui compte'])
            ->assertSee('constat retiré : '.$this->euros('8 400,00').' au 20/05/2026, par Alice Martin');
        $this->actingAs($this->bob);
        $this->assertSame('constat retiré : '.$this->euros('8 400,00').' au 20/05/2026 — Alice Martin', collect($this->history($shared))->last());
        $this->assertSame([915000, 'observed', '2026-03-10', false, 3], $this->kept($shared));

        // Another household and the administrator read and decide nothing of the joint loan either.
        $stored = $this->stored();
        foreach ([$this->carol, $this->admin] as $other) {
            $this->page($other, ['detail' => $shared->id])->assertDontSee($this->euros('9 150,00'))->assertDontSee('Constats du capital restant dû')->assertDontSee($hers->id)
                ->call('startObserving', $hers->id)->assertNotFound();
            $this->page($other)->call('removeObservation', $hers->id)->assertNotFound();
            $this->page($other)->set('observation.on', '2026-04-30')->set('observation.principal', '1')->call('saveObservation', $shared->id)->assertNotFound();
            $this->actingAs($other);
            $this->assertSame([0, 0], [LoanObservation::query()->count(), $shared->observations()->count()]);
            $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $shared->addObservation(CarbonImmutable::parse('2026-04-30'), 1)));
            $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $shared->removeObservation($hers)));
        }
        $this->assertSame($stored, $this->stored());
    }
}
