<?php

namespace Tests\Feature\Loans;

use App\Livewire\Dashboard;
use App\Models\Loan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * The page "Crédits" and the tile of the home page as their readers use them (REQ-20, AD-022):
 * a loan entered with its schedule, its terms corrected, its figures — what was really paid apart
 * from what is estimated, and what is left to repay with its name —, payments set against
 * instalments, an instalment corrected, an early repayment, a loan ended. Amounts are worked out by hand from the schedule of LoanCase and written
 * as a reader sees them, thin spaces included.
 */
class LoanPagesTest extends LoanCase
{
    /** A table in its frame: the frame scrolls, carries the name of the table and is reached from the keyboard. */
    private const FRAME = '/<div class="scroll" role="region" aria-label="[^"]+" tabindex="0">\s*<table style="--c1: [^"]+" class="labelled plain(?: compact)?">/';

    /** The fields of the form of the loan of LoanCase, as a person types them. */
    private const TYPED = [
        'form.name' => 'Prêt auto', 'form.lender' => 'Banque Exemple', 'form.principal' => '10 000,00', 'form.rate' => '5', 'form.instalments' => '12',
        'form.frequency' => 'monthly', 'form.started_on' => '2026-01-05', 'form.first_due_on' => '2026-02-05',
    ];

    public function test_a_loan_is_entered_from_the_page_and_its_schedule_shown_as_an_estimate(): void
    {
        $this->get('/credits')->assertOk()->assertSee('<a href="'.route('loans').'" aria-current="page"', false)
            ->assertSee('Aucun crédit n\'est suivi sur les comptes que vous voyez.', false)
            // What is worked out, and what is not, is said before anything is entered.
            ->assertSee('Seuls les prêts amortissables à taux fixe et à échéances constantes sont calculés ici')
            ->assertSeeInOrder(['Ne sont pas calculés : taux variable ou révisable, différé, prêt in fine, paliers, lissage, assurance calculée sur le capital restant dû', 'première échéance majorée d\'intérêts intercalaires'], false);

        $page = $this->page($this->alice)->call('startCreating')->assertSee('Nouveau crédit')
            ->set(self::TYPED + ['form.account' => $this->courant->id])->call('save')->assertHasNoErrors();
        $loan = Loan::query()->sole();
        $this->assertSame([$this->courant->id, 1000000, 5000, 12, 85607, false, 0, 0, null], [$loan->account_id, $loan->principal_cents, $loan->rate_milli_percent, $loan->instalments, $loan->payment_cents, $loan->payment_given, $loan->insurance_cents, $loan->fees_cents, $loan->followed_from]);
        $this->assertSame($this->reference(), $this->schedule($loan));
        $this->assertSame(0, DB::table('transactions')->count());

        $page->assertSet('openId', $loan->id)->assertSet('editing', '')
            ->assertSee('« Prêt auto » est créé avec un échéancier calculé de 12 échéance(s) : une estimation, à remplacer par l’échéancier du prêteur si vous l’avez. Aucune opération n’est créée.')
            // The list: 10 000,00 left, by the payments — nothing is paid, and five instalments are due without one —; 5 893,91
            // by the schedule alone; 10 000,00 by the payments, under its own name; nothing observed.
            ->assertSeeInOrder(['Vos crédits', 'Capital restant dû retenu', 'Capital restant dû théorique', 'Capital restant dû d\'après les paiements', 'Dernier constat',
                'Prêt auto', 'Banque Exemple', 'Courant Alice', $this->euros('10 000,00'), 'd\'après les paiements', 'Historique incomplet : 5 échéance(s) échue(s) sans paiement qui compte',
                $this->euros('5 893,91'), $this->euros('10 000,00'), 'aucun', $this->euros('856,07'), 'mensuelle', '05/07/2026', $this->euros('856,07'), 'pour information', 'en cours', '5 échéance(s) échue(s) non rapprochée(s)'], false)
            // Its terms, and where its instalment comes from.
            ->assertSeeInOrder(['Prêt auto — chiffres et échéancier', $this->euros('10 000,00').' empruntés auprès de Banque Exemple le 05/01/2026', 'au taux fixe de 5 % l\'an, sur 12 échéance(s) mensuelle(s)', 'à partir du 05/02/2026, prélevées sur « Courant Alice »', $this->euros('856,07'), '(calculée : une estimation)'], false)
            // Nothing paid, nothing deemed paid; planned: 272,89 of interest for 10 272,89 of instalments — an estimate.
            ->assertSeeInOrder(['Paiements rapprochés', '0 échéance(s) rapprochée(s) d\'un paiement réel', $this->euros('0,00'), 'Réputé payé avant le suivi', '0 échéance(s) — estimation', 'Prévu sur tout l\'échéancier', '12 échéance(s) — estimation', $this->euros('10 000,00'), $this->euros('272,89')], false)
            ->assertSeeInOrder(['Coût total prévu du crédit, frais de dossier compris', $this->euros('272,89'), 'une estimation', 'pour '.$this->euros('10 272,89').' d\'échéances prévues'], false)
            // The schedule: each instalment says where it comes from and where it stands.
            ->assertSeeInOrder(['Tableau d\'amortissement', '05/02/2026', $this->euros('10 000,00'), $this->euros('814,40'), $this->euros('41,67'), $this->euros('856,07'), $this->euros('9 185,60'), 'calculée (estimation)', 'non rapprochée'], false)
            ->assertSeeInOrder(['05/01/2027', $this->euros('852,57'), $this->euros('852,57'), $this->euros('3,55'), $this->euros('856,12'), $this->euros('0,00'), 'calculée (estimation)', 'prévue'])
            ->assertSeeInOrder(['Décisions', 'crédit créé, par Alice Martin', 'échéancier calculé : 12 échéance(s), par Alice Martin'])
            ->assertDontSee('ne solde pas le capital');

        // With the instalment of the lender, an insurance, fees, a rate to the thousandth, and a follow-up that starts in April.
        $page->call('startCreating')->set(['form.name' => 'Prêt travaux', 'form.rate' => '3,455', 'form.payment' => '860', 'form.insurance' => '12,5', 'form.fees' => '150', 'form.followed_from' => '2026-04-01', 'form.account' => $this->joint->id] + self::TYPED)
            ->call('save')->assertHasNoErrors()->assertSeeInOrder(['Prêt travaux — chiffres et échéancier', $this->euros('860,00'), '(fournie par le prêteur), plus '.$this->euros('12,50').' d’assurance', 'Frais de dossier : '.$this->euros('150,00'), 'Suivi à partir du 01/04/2026']);
        $works = Loan::query()->where('name', 'Prêt travaux')->sole();
        $this->assertSame([$this->joint->id, 3455, 86000, true, 1250, 15000, '2026-04-01'], [$works->account_id, $works->rate_milli_percent, $works->payment_cents, $works->payment_given, $works->insurance_cents, $works->fees_cents, $works->followed_from?->toDateString()]);
        $this->assertSame(['deemed', 'deemed', 'unmatched'], array_slice($this->states($works), 0, 3));
        $page->assertSeeInOrder(['réputée payée, avant le suivi', 'réputée payée, avant le suivi', 'non rapprochée']);
    }

    public function test_a_last_instalment_far_from_the_others_is_said_when_the_schedule_is_worked_out(): void
    {
        // 10 000,00 at 5 % over 12 months, with 500,00 a month typed in as the figure of the lender: eleven instalments repay
        // 5 148,02 of principal, and the twelfth the 4 851,98 left with their 20,22 of interest — 4 872,20.
        $page = $this->page($this->alice)->call('startCreating')->set(['form.payment' => '500', 'form.account' => $this->courant->id] + self::TYPED)->call('save')->assertHasNoErrors()
            ->assertSee('« Prêt auto » est créé avec un échéancier calculé de 12 échéance(s) : une estimation, à remplacer par l’échéancier du prêteur si vous l’avez. Aucune opération n’est créée. Sa dernière échéance, de '.$this->euros('4 872,20').' le 05/01/2027, solde le capital.');
        $loan = Loan::query()->sole();
        $schedule = $this->schedule($loan);
        $this->assertSame([['2026-02-05', 45833, 4167, 0, 0, 954167, 'computed'], ['2026-12-05', 47779, 2221, 0, 0, 485198, 'computed'], ['2027-01-05', 485198, 2022, 0, 0, 0, 'computed']], [$schedule[1], $schedule[11], $schedule[12]]);
        $this->assertSame(1000000 - 485198, array_sum(array_column(array_slice($schedule, 0, 11), 1)));

        // The field emptied, the instalment is worked out — 856,07 —, and the schedule, on request, with its last instalment: 856,12.
        $page->call('startEditing', $loan->id)->set('form.payment', '')->call('save')->assertHasNoErrors()->call('recalculate', $loan->id)
            ->assertSee('Échéancier recalculé en entier : 12 échéance(s) calculée(s), au taux et à l’échéance du crédit ; la dernière, de '.$this->euros('856,12').' le 05/01/2027, solde le capital.');
        $this->assertSame($this->reference(), $this->schedule($loan));
    }

    public function test_what_is_typed_wrong_is_refused_on_its_field_and_enters_nothing(): void
    {
        $archived = $this->second;
        $archived->forceFill(['archived_at' => now()])->save();
        $typed = self::TYPED + ['form.account' => $this->courant->id];
        $refused = [
            'form.name' => ['form.name' => '  '],
            'form.principal' => ['form.principal' => 'dix mille'],
            'form.rate' => ['form.rate' => '3,4567'],
            'form.instalments' => ['form.instalments' => 'douze'],
            'form.frequency' => ['form.frequency' => 'weekly'],
            'form.started_on' => ['form.started_on' => '05/01/2026'],
            'form.first_due_on' => ['form.first_due_on' => ''],
            'form.followed_from' => ['form.followed_from' => '2026-02-31'],
            'form.payment' => ['form.payment' => '856,077'],
            'form.insurance' => ['form.insurance' => 'x'],
            'form.fees' => ['form.fees' => '1,2,3'],
            // No account, an account that is archived, one of somebody else, one that does not exist: the same answer.
            'form.account' => ['form.account' => ''],
        ];
        foreach ($refused as $field => $changes) {
            $this->page($this->alice)->call('startCreating')->set($changes + $typed)->call('save')->assertHasErrors($field);
        }
        foreach ([$archived->id, $this->bobCourant->id, '11111111-1111-4111-8111-111111111111', 'x'] as $account) {
            $this->page($this->alice)->call('startCreating')->set(['form.account' => $account] + $typed)->call('save')
                ->assertHasErrors('form.account')->assertSee('Choisissez le compte en service sur lequel les échéances sont prélevées.');
        }
        // What the rules of a loan refuse is said in their words.
        $rules = [
            'Un crédit compte de 1 à 600 échéances.' => ['form.instalments' => '601'],
            'Le taux annuel est compris entre 0 et 100 %.' => ['form.rate' => '100,001'],
            'Le capital emprunté est strictement positif' => ['form.principal' => '0'],
            'Échéance insuffisante : elle ne couvre pas les intérêts de la première période' => ['form.payment' => '41,67'],
            'La première échéance ne précède pas la date du prêt.' => ['form.first_due_on' => '2026-01-04'],
            'L’assurance par échéance est positive ou nulle' => ['form.insurance' => '-1'],
        ];
        foreach ($rules as $message => $changes) {
            $this->page($this->alice)->call('startCreating')->set($changes + $typed)->call('save')->assertHasErrors('loans')->assertSee($message);
        }
        $this->page($this->alice)->call('save')->assertNotFound();
        $this->assertSame(0, DB::table('loans')->count());
        // At the bounds, it is entered: 600 instalments, 100 %, 100 000 000 000,00.
        $this->page($this->alice)->call('startCreating')->set(['form.instalments' => '600', 'form.rate' => '100', 'form.principal' => '100 000 000 000,00'] + $typed)->call('save')
            ->assertHasNoErrors()->assertSee($this->euros('100 000 000 000,00'));
        $this->assertSame(1, DB::table('loans')->count());
    }

    public function test_terms_are_corrected_and_the_schedule_recalculated_only_on_request(): void
    {
        $loan = $this->loan(null, ['insurance_cents' => 1250, 'fees_cents' => 15000]);
        $page = $this->page($this->alice, ['detail' => $loan->id])->call('startEditing', $loan->id)
            ->assertSee('Modifier le crédit')->assertSet('editing', $loan->id)
            // The form holds what was entered; the instalment was worked out: its field is empty.
            ->assertSet('form.name', 'Prêt auto')->assertSet('form.principal', "10\u{202F}000,00")->assertSet('form.rate', '5')->assertSet('form.instalments', '12')
            ->assertSet('form.payment', '')->assertSet('form.insurance', '12,50')->assertSet('form.fees', '150,00')->assertSet('form.started_on', '2026-01-05')->assertSet('form.followed_from', '');

        // 4,2 % instead of 5 %: the instalment of the loan becomes 852,41, and its schedule stays as it was.
        $page->set('form.rate', '4,2')->call('save')->assertHasNoErrors()->assertSet('editing', '')
            ->assertSee('« Prêt auto » est modifié. Son échéancier n’a pas été recalculé : demandez-le par « Recalculer l’échéancier » si les nouvelles conditions doivent s’y lire.')
            ->assertSee('au taux fixe de 4,2 % l\'an', false)->assertSee('crédit modifié : taux, échéance, par Alice Martin');
        $this->assertSame([4200, 85241], [$loan->refresh()->rate_milli_percent, $loan->payment_cents]);
        $this->assertSame($this->reference(insurance: 1250), $this->schedule($loan));

        // On request: 818,91 of principal and 35,00 of interest for the first instalment, and so on.
        $page->call('recalculate', $loan->id)->assertHasNoErrors()
            // The last instalment: 849,48 left + 2,97 of interest + 12,50 of insurance.
            ->assertSee('Échéancier recalculé en entier : 12 échéance(s) calculée(s), au taux et à l’échéance du crédit ; la dernière, de '.$this->euros('864,95').' le 05/01/2027, solde le capital. C’est une estimation, pas l’échéancier de la banque.');
        $this->assertSame(['2026-02-05', 81741, 3500, 1250, 0, 918259, 'computed'], $this->schedule($loan)[1]);

        // A payment set against the second instalment holds everything before it: said, and nothing recalculated.
        $loan->match($this->instalment($loan, 2), $this->line($this->courant, '2026-03-05', -86491));
        $before = $this->schedule($loan);
        $page->call('recalculate', $loan->id)->assertHasErrors('loans')->assertSee('Une échéance suivante est déjà rapprochée d’un paiement : détachez-la d’abord');
        $page->call('recalculate', $loan->id, $this->instalment($loan, 1)->id)->assertHasErrors('loans');
        $this->assertSame($before, $this->schedule($loan));
        $page->call('recalculate', $loan->id, $this->instalment($loan, 2)->id)->assertHasNoErrors()->assertSee('Suite recalculée après l’échéance n° 2 : 10 échéance(s) calculée(s)');
        $this->assertSame($before, $this->schedule($loan));
        // An instalment of another loan is no point of this one to start from.
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $page->call('recalculate', $loan->id, $this->instalment($other, 2)->id)->assertNotFound();

        // Over, as a person says; then not.
        $this->page($this->alice, ['detail' => $loan->id])->call('end', $loan->id)
            ->assertSee('« Prêt auto » est terminé : son échéancier et son historique sont conservés, et il n’est plus compté dans le capital restant dû.')
            ->assertSee('terminé le 15/06/2026')->assertSee('Rouvrir le crédit')
            ->call('reopen', $loan->id)->assertSee('« Prêt auto » est rouvert.')->assertDontSee('terminé le 15/06/2026')->assertSee('Terminer le crédit');
        $this->assertNull($loan->refresh()->ended_on);
    }

    public function test_payments_are_set_against_instalments_from_the_page(): void
    {
        $loan = $this->loan();
        $first = $this->line($this->courant, '2026-02-05', -85607);
        $second = $this->line($this->courant, '2026-03-06', -80000);
        $twin = $this->line($this->courant, '2026-03-09', -80000, 'CARTE GARAGE EXEMPLE');
        $fifth = $this->line($this->courant, '2026-06-05', -90000);
        $register = $this->register();
        [$one, $two, $five] = [$this->instalment($loan, 1), $this->instalment($loan, 2), $this->instalment($loan, 5)];

        // The line of exactly 856,07 is proposed for the first instalment, and for it alone; nothing is set by the page itself.
        $page = $this->page($this->alice, ['detail' => $loan->id])
            ->assertSeeInOrder(['Proposé :', '05/02/2026 — '.self::DEBIT.' ('.$this->euros('856,07').')', 'Rapprocher ce paiement'])
            ->assertSeeInOrder(['Échéances échues non rapprochées', '5']);
        $this->assertSame([1, 0], [substr_count($page->html(), 'Proposé :'), DB::table('loan_instalments')->whereNotNull('transaction_id')->count()]);

        $page->call('match', $one->id, $first->id)->assertHasNoErrors()
            ->assertSee('Échéance n° 1 rapprochée de « '.self::DEBIT.' » du 05/02/2026 ('.$this->euros('856,07').'). Aucune opération n’est créée ni modifiée.')
            ->assertSeeInOrder(['calculée (estimation)', 'payée', '05/02/2026 — '.self::DEBIT, 'payé '.$this->euros('856,07'), 'Détacher'])
            // Matched: 856,07 really paid, of which 814,40 of principal and 41,67 of interest — as the estimate splits it.
            ->assertSeeInOrder(['Paiements rapprochés', '1 échéance(s) rapprochée(s) d\'un paiement réel', $this->euros('856,07'), $this->euros('814,40'), $this->euros('41,67'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('41,67')], false)
            ->assertSee('1 échéance(s) calculée(s) — une estimation —')
            // Left to repay: 9 185,60 kept, by the payments — an estimate, with four instalments due that wait —; each other value under its name.
            ->assertSeeInOrder(['Capital restant dû retenu au 15/06/2026', $this->euros('9 185,60'), 'd\'après les paiements', 'Estimation : une ventilation calculée ou une échéance réputée payée entre dans ce calcul.',
                'Historique incomplet : 4 échéance(s) échue(s) sans paiement qui compte', 'Capital restant dû théorique au 15/06/2026', $this->euros('5 893,91'),
                'Capital restant dû d\'après les paiements', $this->euros('9 185,60'), 'Dernier constat', 'aucun', 'Échéances échues non rapprochées', '4'], false)
            ->assertSee(route('transactions', ['compte' => $this->courant->id, 'libelle' => $first->label_key, 'du' => '2026-02-05', 'au' => '2026-02-05']));

        // No line of 856,07 for the second: the person chooses among the lines of the account around the 5th of March.
        $page->call('choose', $two->id)->assertSet('matchingId', $two->id)
            ->assertSeeInOrder(['Paiement de l\'échéance n° 2 — '.$this->euros('856,07').' attendus le 05/03/2026', '06/03/2026', self::DEBIT, $this->euros('800,00'), $this->euros('-56,07'), 'Rapprocher', '09/03/2026', 'CARTE GARAGE EXEMPLE'], false)
            ->call('match', $two->id, $second->id)->assertSet('matchingId', '')
            // 800,00 for 856,07: paid in part, and the gap stays in sight.
            ->assertSeeInOrder(['partiellement payée', '06/03/2026 — '.self::DEBIT, 'payé '.$this->euros('800,00').' pour '.$this->euros('856,07').' attendus : écart de '.$this->euros('-56,07')])
            ->call('match', $five->id, $fifth->id)
            ->assertSeeInOrder(['payée avec écart', 'payé '.$this->euros('900,00').' pour '.$this->euros('856,07').' attendus : écart de '.$this->euros('43,93')])
            // Matched: the first and the fifth, paid 43,93 over what was expected of them — 814,40 + 828,06 = 1 642,46 of principal,
            // 41,67 + 28,01 = 69,68 of interest. Really paid: 856,07 + 800,00 + 900,00 = 2 556,07, the instalment paid in part included.
            ->assertSeeInOrder(['Paiements rapprochés', '2 échéance(s) rapprochée(s) d\'un paiement réel qui couvre leur total attendu',
                '1 échéance(s) partiellement payée(s) : '.$this->euros('800,00').' payés', 'pour '.$this->euros('856,07').' attendus — aucune de leurs parts n\'est comptée',
                $this->euros('2 556,07'), $this->euros('1 642,46'), $this->euros('69,68'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('69,68')], false)
            ->assertSee('Écart entre les paiements et le total attendu des échéances payées : '.$this->euros('43,93').'.')
            // Left to repay, by the payments: 10 000,00 − 1 642,46 = 8 357,54 — the 817,80 of the instalment paid in part are not
            // taken off. Three instalments due have no payment that counts: the second, paid in part, the third and the fourth.
            ->assertSeeInOrder(['Capital restant dû retenu au 15/06/2026', $this->euros('8 357,54'), 'd\'après les paiements', 'Historique incomplet : 3 échéance(s) échue(s) sans paiement qui compte',
                'Capital restant dû théorique au 15/06/2026', $this->euros('5 893,91'), 'Capital restant dû d\'après les paiements', $this->euros('8 357,54')], false);
        // What the rules refuse is said: the line of the first instalment pays no other.
        $page->call('match', $this->instalment($loan, 3)->id, $first->id)->assertHasErrors('loans')->assertSee('Cette opération paie déjà une échéance');
        $page->call('unmatch', $this->instalment($loan, 3)->id)->assertHasErrors('loans')->assertSee('Aucun paiement n’est lié à cette échéance.');

        // Not a line, not a version was written by any of this.
        $this->assertSame($register, $this->register());

        // The line removed from the register: the instalment waits again, and the page says why.
        $second->delete();
        $page = $this->page($this->alice, ['detail' => $loan->id])->assertSee('Le paiement lié ne compte plus : opération supprimée, déplacée sur un autre compte ou qui n\'est plus un paiement.', false)
            ->assertSeeInOrder(['Paiements rapprochés', '2 échéance(s) rapprochée(s) d\'un paiement réel'], false);
        $page->call('unmatch', $two->id)->assertHasNoErrors()->assertSee('Échéance n° 2 détachée de son paiement. L’opération reste telle quelle au registre.')
            ->assertDontSee('Le paiement lié ne compte plus');
        $second->restore();
        // Nothing but what the test itself did to its own line was written in the register.
        $this->assertSame(4, DB::table('transactions')->count());
        $this->assertSame(['created', 'deleted', 'restored'], DB::table('transaction_versions')->where('transaction_id', $second->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame(4 + 2, DB::table('transaction_versions')->count());
        // An identifier that is no instalment, no line, or a line of somebody else: not found.
        $this->actingAs($this->bob);
        $hidden = $this->line($this->bobCourant, '2026-04-05', -85607);
        foreach ([[$two->id, $hidden->id], [$two->id, 'x'], ['x', $twin->id], [$two->id, '11111111-1111-4111-8111-111111111111']] as [$instalment, $line]) {
            $this->page($this->alice, ['detail' => $loan->id])->call('match', $instalment, $line)->assertNotFound();
        }
        $this->assertNull($this->instalment($loan, 2)->transaction_id);
    }

    public function test_an_instalment_is_corrected_and_an_early_repayment_added_from_the_page(): void
    {
        $loan = $this->loan();
        $third = $this->instalment($loan, 3);
        $page = $this->page($this->alice, ['detail' => $loan->id])->call('startCorrecting', $third->id)
            ->assertSee('Corriger l\'échéance n° 3', false)->assertSet('part', ['due_on' => '2026-04-05', 'principal' => '821,20', 'interest' => '34,87', 'insurance' => '0,00', 'fees' => '0,00']);

        // What is typed wrong is refused on its field, and what the rules refuse in their words.
        $page->set('part.principal', '9,999')->call('correct')->assertHasErrors('part.principal');
        $page->set('part.principal', '900')->set('part.due_on', '07/04/2026')->call('correct')->assertHasErrors('part.due_on');
        $page->set('part.due_on', '2026-05-06')->call('correct')->assertHasErrors('loans')->assertSee('La date d’une échéance reste entre celle de l’échéance précédente et celle de la suivante.');
        $this->assertSame($this->reference(), $this->schedule($loan));

        // 900,00 of principal on the 7th of April, with 5,00 of fees.
        $page->set('part.due_on', '2026-04-07')->set('part.fees', '5')->call('correct')->assertHasNoErrors()->assertSet('correctingId', '')
            ->assertSee('Échéance n° 3 corrigée. Le capital restant dû des échéances suivantes est recalculé par soustraction ; leurs autres montants ne changent pas. Aucune opération bancaire n’est modifiée.')
            ->assertSeeInOrder(['07/04/2026', $this->euros('8 367,80'), $this->euros('900,00'), $this->euros('34,87'), $this->euros('0,00'), $this->euros('5,00'), $this->euros('939,87'), $this->euros('7 467,80'), 'corrigée à la main'])
            // 10 078,80 would be repaid for 10 000,00 borrowed: said, with the way out.
            ->assertSeeInOrder(['L\'échéancier ne solde pas le capital : la somme des capitaux remboursés est de '.$this->euros('10 078,80').' pour', $this->euros('10 000,00').' empruntés', 'Corrigez les échéances, ou recalculez la suite.'], false)
            ->assertSee('échéance n° 3 corrigée, par Alice Martin');
        $this->assertSame(['2026-04-07', 90000, 3487, 0, 500, 746780, 'manual'], $this->schedule($loan)[3]);
        $page->call('recalculate', $loan->id, $third->id)->assertDontSee('ne solde pas le capital');
        $this->assertSame(['2027-01-05', 77113, 321, 0, 0, 0, 'computed'], $this->schedule($loan)[12]);

        // An early repayment of 2 000,00 on the 20th of June, with 30,00 of fees: the loan ends on the 5th of November.
        $page->set('early.on', '2026-06-20')->set('early.principal', '2 000')->set('early.fees', '30')->call('repayEarly', $loan->id)->assertHasNoErrors()
            ->assertSet('early', ['on' => '', 'principal' => '', 'fees' => ''])
            ->assertSee('Remboursement anticipé de '.$this->euros('2 000,00').' ajouté à l’échéancier le 20/06/2026 ; suite recalculée à échéance constante : 5 échéance(s). Aucune opération n’est créée');
        $schedule = $this->schedule($loan);
        // 5 814,46 were left after the fifth instalment as recalculated: 3 814,46 after the repayment.
        $this->assertSame([11, ['2026-06-20', 200000, 0, 0, 3000, 381446, 'manual'], '2026-11-05', 0], [count($schedule), $schedule[6], $schedule[11][0], $schedule[11][5]]);
        $page->assertSeeInOrder(['20/06/2026', $this->euros('5 814,46'), $this->euros('2 000,00'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('30,00'), $this->euros('2 030,00'), $this->euros('3 814,46'), 'corrigée à la main', 'prévue']);
        // Refused on its field, or by the rules.
        $page->set('early.principal', '100')->call('repayEarly', $loan->id)->assertHasErrors('early.on');
        $page->set('early.on', '2026-06-25')->set('early.principal', 'cent')->call('repayEarly', $loan->id)->assertHasErrors('early.principal');
        $page->set('early.principal', '3 814,47')->call('repayEarly', $loan->id)->assertHasErrors('loans')->assertSee('ne dépasse pas le capital restant dû à sa date ('.$this->euros('3 814,46').')');
        $this->assertSame($schedule, $this->schedule($loan));
        $this->assertSame(0, DB::table('transactions')->count());
        // An instalment that is none of the reader's, or none at all.
        foreach (['x', '11111111-1111-4111-8111-111111111111', ''] as $id) {
            $this->page($this->alice, ['detail' => $loan->id])->call('startCorrecting', $id)->assertNotFound();
        }
        $this->page($this->alice, ['detail' => $loan->id])->call('correct')->assertNotFound();
    }

    public function test_what_is_left_to_repay_says_what_it_rests_on(): void
    {
        // The loan of LoanCase, followed from the 1st of March: its first instalment is deemed paid — 814,40 of principal,
        // an estimate. The second, worked out here, is paid as planned; the third is corrected by hand — 5,00 of fees
        // more — and paid; the fourth is paid in part.
        $loan = $this->loan(null, ['followed_from' => '2026-03-01']);
        $loan->correct($this->instalment($loan, 3), CarbonImmutable::parse('2026-04-05'), 82120, 3487, 0, 500);
        foreach ([2 => ['2026-03-05', -85607], 3 => ['2026-04-05', -86107], 4 => ['2026-05-05', -50000]] as $number => [$on, $cents]) {
            $loan->match($this->instalment($loan, $number), $this->line($this->courant, $on, $cents));
        }
        $this->assertSame(['deemed', 'paid', 'paid', 'partial', 'unmatched', 'planned'], array_slice($this->states($loan), 0, 6));

        // Left to repay, by the payments: 10 000,00 − 817,80 − 821,20 of the two instalments paid − 814,40 deemed repaid = 7 546,60.
        // The 824,63 of the instalment paid in part are not taken off. An estimate: a split worked out here and an instalment
        // deemed paid enter it; and two instalments due have no payment that counts — the fourth, paid in part, and the fifth.
        $this->assertSame(754660, $this->figures($loan)['outstanding']['cents']);
        $this->assertSame(['payments', true, 2, 1000000, 81780 + 82120 + 81440], array_values(array_intersect_key($this->figures($loan)['outstanding'], array_flip(['origin', 'estimated', 'missing', 'base', 'repaid']))));
        $this->page($this->alice, ['detail' => $loan->id])->assertSeeInOrder([
            'Prêt auto — chiffres et échéancier', 'Capital restant dû retenu au 15/06/2026', $this->euros('7 546,60'), 'd\'après les paiements',
            'Estimation : une ventilation calculée ou une échéance réputée payée entre dans ce calcul.',
            'Historique incomplet : 2 échéance(s) échue(s) sans paiement qui compte — la dette est peut-être surestimée.',
            'Capital restant dû théorique au 15/06/2026', $this->euros('5 893,91'),
            'Capital restant dû d\'après les paiements', $this->euros('7 546,60'),
            'Capital emprunté moins le capital de 2 échéance(s) payée(s)',
            '(1 calculée(s), donc de ventilation estimée ; 0 fournie(s) par le prêteur ;',
            '1 corrigée(s) à la main) et moins '.$this->euros('814,40').' de capital réputé remboursé',
            'avant le suivi (toujours une estimation). Une échéance partiellement payée ne le diminue pas.',
            'Dernier constat', 'aucun',
        ], false);
        // The home page sums the loans up: the value kept, where it comes from, and what is to be known of it.
        $tile = Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder([
            'Capital restant dû', $this->euros('7 546,60'), 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :',
            '0 constatée(s), 0 actualisée(s) depuis un constat,', '1 d\'après les paiements.',
            'Estimation pour 1 d\'entre eux : une ventilation calculée ou une échéance réputée payée entre dans le calcul.',
            'Historique de paiements incomplet pour 1 d\'entre eux : la dette est peut-être surestimée.',
        ], false);
        $this->assertSame(['cents' => 754660, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 1], 'estimated' => 1, 'incomplete' => 1, 'incoherent' => 0], $tile->viewData('loans'));

        // A second loan, on the joint account, whose only instalment paid comes from the lender: the same twelve instalments
        // as a file would give them. 10 000,00 − 814,40 = 9 185,60 left; with the first loan: 16 732,20.
        $joint = $this->loan($this->joint, ['name' => 'Prêt commun']);
        $joint->replaceSchedule(array_map(fn (int $number) => ['due_on' => self::DUE[$number], 'principal' => self::SCHEDULE[$number][0], 'interest' => self::SCHEDULE[$number][1], 'insurance' => 0, 'fees' => 0, 'balance' => self::SCHEDULE[$number][2]], array_keys(self::SCHEDULE)));
        $joint->match($this->instalment($joint, 1), $this->line($this->joint, '2026-02-05', -85607));
        // Its split comes from the lender: the value kept is no estimate, and its detail does not say it is one — the
        // list above it still says so of the first loan.
        $this->assertSame(['payments', false, 4], [$this->figures($joint)['outstanding']['origin'], $this->figures($joint)['outstanding']['estimated'], $this->figures($joint)['outstanding']['missing']]);
        $detail = $this->page($this->alice, ['detail' => $joint->id])->assertSeeInOrder([
            'Prêt commun — chiffres et échéancier', 'Capital restant dû retenu au 15/06/2026', $this->euros('9 185,60'), 'd\'après les paiements',
            'Historique incomplet : 4 échéance(s) échue(s) sans paiement qui compte',
            'Capital restant dû d\'après les paiements', $this->euros('9 185,60'), 'Capital emprunté moins le capital de 1 échéance(s) payée(s)',
            '(0 calculée(s), donc de ventilation estimée ; 1 fournie(s) par le prêteur ;', '0 corrigée(s) à la main) et moins '.$this->euros('0,00').' de capital réputé remboursé',
        ], false);
        $this->assertStringNotContainsString('Estimation : une ventilation calculée', Str::after($detail->html(), 'Prêt commun — chiffres et échéancier'));
        $this->assertStringContainsString('Estimation : une ventilation calculée', Str::before($detail->html(), 'Prêt commun — chiffres et échéancier'));
        $both = Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder([
            'Capital restant dû', $this->euros('16 732,20'), 'Valeur retenue, sur 2 crédit(s) en cours de ces comptes :', '2 d\'après les paiements.',
            'Estimation pour 1 d\'entre eux', 'Historique de paiements incomplet pour 2 d\'entre eux',
        ], false);
        $this->assertSame(['cents' => 1673220, 'count' => 2, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 2], 'estimated' => 1, 'incomplete' => 2, 'incoherent' => 0], $both->viewData('loans'));
        // Bob reads the joint loan alone: nothing of what Alice's own loan rests on is in what the home page tells him —
        // no estimate, one loan, one history that is incomplete.
        $his = Livewire::actingAs($this->bob)->test(Dashboard::class)
            ->assertSeeInOrder(['Capital restant dû', $this->euros('9 185,60'), 'Valeur retenue, sur 1 crédit(s) en cours de ces comptes :', '1 d\'après les paiements.', 'Historique de paiements incomplet pour 1 d\'entre eux'], false)
            ->assertDontSee('Estimation pour')->assertDontSee($this->euros('814,40'))->assertDontSee($this->euros('7 546,60'))->assertDontSee($this->euros('16 732,20'));
        $this->assertSame(['cents' => 918560, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 1], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0], $his->viewData('loans'));
    }

    public function test_wide_tables_scroll_inside_their_frame_and_never_widen_the_page(): void
    {
        // A loan open: the list of loans, the figures and the thirteen columns of the schedule, each in a frame that scrolls.
        $loan = $this->loan();
        $html = (string) $this->get('/credits?detail='.$loan->id)->assertOk()->getContent();
        $this->assertSame([3, 3], [preg_match_all(self::FRAME, $html), preg_match_all('/<\/table>\s*<\/div>/', $html)]);
        $this->assertSame(3, substr_count($html, '<table'));
        // The lines to choose from for an instalment are a table inside the schedule, in a frame of its own.
        $this->line($this->courant, '2026-02-05', -85607);
        $chosen = $this->page($this->alice, ['detail' => $loan->id])->call('choose', $this->instalment($loan, 1)->id)->html();
        $this->assertSame([4, 4], [substr_count($chosen, '<table'), preg_match_all(self::FRAME, $chosen)]);
        // The observations of what is left to repay, once one is entered, are a table of their own, in a frame of its own.
        $loan->addObservation(CarbonImmutable::parse('2026-03-31'), 760000);
        $observed = (string) $this->get('/credits?detail='.$loan->id)->assertOk()->getContent();
        $this->assertSame([4, 4, 4], [substr_count($observed, '<table'), preg_match_all(self::FRAME, $observed), preg_match_all('/<\/table>\s*<\/div>/', $observed)]);
        // The one rule that makes such a frame scroll, without any script.
        $this->assertStringContainsString('.scroll { position: relative; overflow-x: auto; }', (string) file_get_contents(public_path('css/app.css')));
    }

    public function test_the_home_page_sums_up_what_is_left_to_repay_of_the_loans_that_run(): void
    {
        $tile = fn (array $query = []) => Livewire::actingAs($this->alice)->withQueryParams($query)->test(Dashboard::class);
        $tile()->assertSeeInOrder(['Capital restant dû', $this->euros('0,00'), 'Valeur retenue, sur 0 crédit(s) en cours de ces comptes.', 'href="'.route('loans').'"'], false);

        $auto = $this->loan();
        // 15 000,00 at 3,45 % since February 2025 on the joint account, followed from 2026: the 11 instalments of 2025 are
        // deemed paid — 2 560,14 of principal, an estimate —, and 12 439,86 are left.
        $works = $this->loan($this->joint, ['name' => 'Prêt travaux', 'principal_cents' => 1500000, 'rate_milli_percent' => 3450, 'instalments' => 60, 'started_on' => '2025-01-20', 'first_due_on' => '2025-02-20', 'followed_from' => '2026-01-01']);
        $this->assertSame([11, 256014, 1243986], [$this->figures($works)['deemed']['count'], $this->figures($works)['deemed']['principal'], $this->figures($works)['outstanding']['cents']]);
        // Nothing paid on the first loan: 10 000,00 + 12 439,86.
        $tile()->assertSeeInOrder(['Capital restant dû', $this->euros('22 439,86'), 'Valeur retenue, sur 2 crédit(s) en cours de ces comptes :']);

        // The first instalment of the first loan paid: 814,40 less.
        $auto->match($this->instalment($auto, 1), $this->line($this->courant, '2026-02-05', -85607));
        $tile()->assertSeeInOrder(['Capital restant dû', $this->euros('21 625,46'), 'sur 2 crédit(s)']);
        // On the accounts ticked only; and a loan that is over is no longer a debt.
        $tile(['comptes' => $this->courant->id])->assertSeeInOrder(['Capital restant dû', $this->euros('9 185,60'), 'sur 1 crédit(s)']);
        $tile(['comptes' => $this->second->id])->assertSeeInOrder(['Capital restant dû', $this->euros('0,00'), 'sur 0 crédit(s)']);
        $works->end(now()->toImmutable());
        $tile()->assertSeeInOrder(['Capital restant dû', $this->euros('9 185,60'), 'sur 1 crédit(s)']);
        // An instalment to come changes nothing of it, whatever the period shown.
        $tile(['periode' => 'this-year'])->assertSeeInOrder(['Capital restant dû', $this->euros('9 185,60'), 'sur 1 crédit(s)']);
    }
}
