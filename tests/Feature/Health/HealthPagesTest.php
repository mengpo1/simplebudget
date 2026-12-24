<?php

namespace Tests\Feature\Health;

use App\Enums\HealthPayer;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Health\Coverage;
use App\Livewire\Dashboard;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * The page "Santé et remboursements" and the tile of the home page, as their readers use them
 * (REQ-19, AD-022): expenses, refunds and what is left; refunds that wait and what is proposed for
 * them; what a person says of a follow-up — and nothing that a forged request could force.
 * Amounts are worked out by hand and written as a reader sees them, thin spaces included.
 */
class HealthPagesTest extends HealthCase
{
    /** A table in its frame: the frame scrolls, carries the name of the table and is reached from the keyboard. */
    private const FRAME = '/<div class="scroll" role="region" aria-label="[^"]+" tabindex="0">\s*<table style="--c1: [^"]+" class="labelled plain(?: compact)?">/';

    private const DOCTOR = 'CARTE DOCTEUR MARTIN';

    private const PHARMACY = 'CARTE PHARMACIE DU PARC';

    private const CPAM = 'VIR SEPA CPAM DU RHONE';

    /** A sum received that a person classified as health, as in the register: it then waits on the page. */
    private function received(string $on, int $cents, string $label = self::CPAM): Transaction
    {
        return $this->line($this->courant, $on, $cents, $label, 'health.care');
    }

    public function test_the_page_follows_expenses_their_refunds_and_what_is_left(): void
    {
        // 100,00 at the doctor's in March, 45,00 at the pharmacy in April; 70,00 from the health insurance in March.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $pharmacy = $this->line($this->courant, '2026-04-10', -4500, self::PHARMACY);
        $refund = $this->received('2026-03-17', 7000);

        $this->actingAs($this->alice)->get('/sante')->assertOk()
            ->assertSee('<title>Santé et remboursements — SimpleBudget</title>', false)
            ->assertSee('href="'.route('health').'" aria-current="page"', false);

        // 145,00 paid, nothing refunded yet. The refund waits: the doctor is the only expense paid before it.
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['Dépenses de santé payées', $this->euros('145,00'), 'Remboursements reçus', $this->euros('0,00'), 'Reste à charge actuel', $this->euros('145,00'), 'Remboursements attendus', $this->euros('0,00'), 'Suivis terminés', '0'])
            ->assertSeeInOrder(['10/04/2026', self::PHARMACY, 'Santé › Pharmacie', 'Courant Alice', $this->euros('45,00'), 'non remboursée', '03/03/2026', self::DOCTOR, $this->euros('100,00'), 'non remboursée'])
            ->assertSeeInOrder(['Remboursements à associer', '17/03/2026', self::CPAM, 'sans doute : Assurance maladie', $this->euros('70,00'), $this->euros('70,00'), '« '.self::DOCTOR.' » du 03/03/2026', 'reste à charge '.$this->euros('100,00'), 'seule dépense compatible', 'Associer '.$this->euros('70,00')])
            // What the expected refunds are not stays written under their amount; how attaching works is behind the « ⓘ ».
            ->assertSeeInOrder(['Remboursements attendus', $this->euros('0,00'), 'Noté par vous : ni une recette, ni une certitude.'])
            ->assertSeeHtmlInOrder(['Remboursements à associer', 'class="info-pop"', 'associer ne crée aucune opération et ne change ni date ni montant'])
            ->assertSeeHtml('/transactions?compte='.$this->courant->id.'&amp;libelle=DOCTEUR%20MARTIN&amp;du=2026-03-03&amp;au=2026-03-03');
        // A proposal is worked out when the page is shown: nothing was stored, nothing applied.
        $this->assertSame([0, 0], [DB::table('reimbursements')->count(), DB::table('health_followups')->count()]);

        // The doctor is opened; the refund chosen fills in the smaller of what is left of the two: 70,00.
        $page->call('open', $doctor->id)
            ->assertSee('Remboursements de « '.self::DOCTOR.' »')->assertSee('Aucun remboursement n\'est associé à cette dépense.', false)
            ->assertSee('17/03/2026 — '.self::CPAM.' (Courant Alice) —')->assertSee('au plus '.$this->euros('70,00'))
            ->set('form.refund', $refund->id)->assertSet('form.amount', '70,00')
            // She sets 50,00 only. The dictionary alone had classified the doctor: setting a refund against it makes that her choice,
            // and the notice no longer says that no line was changed. No other line bears either label: none followed.
            ->set('form.amount', '50,00')->call('attachChosen')->assertHasNoErrors()
            ->assertSee($this->euros('50,00').' de « '.self::CPAM.' » associés à « '.self::DOCTOR.' ». Aucune opération n’est créée, et chacune garde son montant et sa date. Cette association vaut choix de catégorie fait à la main, gardé dans l’historique des opérations concernées.')
            ->assertDontSee('ni modifiée')->assertDontSee('ont suivi')
            // The expense stays open, its « Dissocier » in sight, and the notice leads there (REC-005).
            ->assertSet('openId', $doctor->id)->assertSeeHtml('<a href="#detail">Voir la dépense, et dissocier si besoin</a>')->assertSeeHtml('id="detail"')
            ->assertSet('form.refund', '')->assertSet('form.amount', '')
            ->assertSeeInOrder(['03/03/2026', self::DOCTOR, $this->euros('100,00'), $this->euros('50,00'), $this->euros('50,00'), 'partiellement remboursée'])
            ->assertSeeInOrder(['Remboursements de «', '17/03/2026 — '.self::CPAM, 'reçu '.$this->euros('70,00'), $this->euros('50,00'), 'Alice Martin', '15/06/2026', 'pris en compte', 'Dissocier le remboursement'])
            // 145,00 - 50,00 = 95,00 left; 20,00 of the refund still wait, and nothing else is proposed for them.
            ->assertSeeInOrder(['Remboursements reçus', $this->euros('50,00'), 'Reste à charge actuel', $this->euros('95,00')])
            ->assertSeeInOrder(['Remboursements à associer', self::CPAM, $this->euros('70,00'), $this->euros('20,00'), 'Aucune dépense compatible']);
        // The payer guessed from the label is kept with the refund.
        $this->assertSame(HealthPayer::HealthInsurance, HealthFollowup::query()->findOrFail($refund->id)->payer);

        // The same refund chosen again corrects the amount: 70,00 at most, instead of the 50,00 already set. Both lines
        // now carry a choice made by hand: this time nothing of them is written, and the notice says so.
        $this->travel(2)->minutes();
        $page->assertSee('déjà associé '.$this->euros('50,00').', au plus '.$this->euros('70,00'))
            ->set('form.refund', $refund->id)->assertSet('form.amount', '70,00')->call('attachChosen')->assertHasNoErrors()
            ->assertSee($this->euros('70,00').' de « '.self::CPAM.' » associés à « '.self::DOCTOR.' ». Aucune opération n’est créée ni modifiée : chacune garde son montant et sa date.')
            ->assertSeeInOrder(['03/03/2026', self::DOCTOR, $this->euros('100,00'), $this->euros('70,00'), $this->euros('30,00'), 'partiellement remboursée'])
            ->assertSeeInOrder(['Remboursements de «', $this->euros('50,00'), 'Alice Martin', 'dissocié le 15/06/2026 par Alice Martin', $this->euros('70,00'), 'pris en compte'])
            ->assertSee('Aucun remboursement n\'attend.', false);
        $this->assertSame([[5000, false], [7000, true]], DB::table('reimbursements')->orderBy('created_at')->get()->map(fn (object $row) => [$row->amount_cents, $row->undone_at === null])->all());

        // The payer is corrected, or taken back.
        $page->call('setPayer', $refund->id, 'mutual')->assertSee('Organisme enregistré : Mutuelle.');
        $this->assertSame(HealthPayer::Mutual, HealthFollowup::query()->findOrFail($refund->id)->payer);
        $page->call('setPayer', $refund->id, '')->assertSee('Organisme retiré.');
        $this->assertNull(HealthFollowup::query()->findOrFail($refund->id)->payer);

        // 40,00 are noted as still expected for the doctor: counted for the 30,00 that are left, and no more.
        $page->set('form.expected', '40,00')->call('expect', $doctor->id)->assertHasNoErrors()
            ->assertSee('Remboursement attendu noté : '.$this->euros('40,00').'. Ce n’est ni une recette, ni une certitude.')
            ->assertSeeInOrder(['Remboursements attendus', $this->euros('30,00'), 'Suivis terminés'])
            ->assertSeeInOrder(['03/03/2026', self::DOCTOR, $this->euros('100,00'), $this->euros('70,00'), $this->euros('40,00'), $this->euros('30,00')]);
        // The follow-up of the pharmacy ends with its 45,00 left: nothing is expected for it; that is what it cost.
        $page->call('close', $pharmacy->id)->assertSee('Suivi terminé : plus rien n’est attendu pour cette dépense.')
            ->assertSeeInOrder(['Suivis terminés', '1', 'Reste à charge définitif : '.$this->euros('45,00')])
            ->assertSeeInOrder([self::PHARMACY, 'suivi terminé', 'Rouvrir le suivi', self::DOCTOR, 'partiellement remboursée', 'Terminer le suivi']);
        $this->assertSame([$this->alice->id, 4000], [HealthFollowup::query()->findOrFail($pharmacy->id)->closed_by, HealthFollowup::query()->findOrFail($doctor->id)->expected_cents]);
        $page->call('reopen', $pharmacy->id)->assertSee('Suivi rouvert.')->assertSeeInOrder(['Suivis terminés', '0']);
        // The note is taken back by leaving the field empty.
        $page->set('form.expected', '')->call('expect', $doctor->id)->assertSee('Plus aucun remboursement attendu')->assertSeeInOrder(['Remboursements attendus', $this->euros('0,00'), 'Suivis terminés']);

        // Undone from the detail: the doctor is not refunded any more, the refund waits again — and nothing was erased.
        $page->call('undo', $this->relation($doctor, $refund)->id)->assertHasNoErrors()
            // Not said as an undoing of everything: the category chosen when attaching stays, and where to change it is one link away.
            ->assertSee('Remboursement dissocié : '.$this->euros('70,00').' redeviennent à associer. Ce n’est pas une annulation : les deux opérations gardent leur montant, leur date et leur catégorie (le remboursement reste classé en « Santé ›')
            ->assertSeeHtml('/transactions?compte='.$this->courant->id.'&amp;libelle=CPAM%20DU%20RHONE&amp;du=2026-03-17&amp;au=2026-03-17">Changer sa catégorie dans les opérations</a>')
            ->assertSeeInOrder(['03/03/2026', self::DOCTOR, $this->euros('100,00'), $this->euros('0,00'), $this->euros('100,00'), 'non remboursée'])
            ->assertSeeInOrder(['Remboursements à associer', self::CPAM, $this->euros('70,00'), $this->euros('70,00')]);
        $this->assertSame([2, 0, 3], [DB::table('reimbursements')->count(), DB::table('reimbursements')->whereNull('undone_at')->count(), DB::table('transactions')->count()]);
    }

    public function test_a_sum_received_from_a_health_payer_waits_without_being_classified_first(): void
    {
        // March: 100,00 at the doctor's; then four sums received, entered as a statement would give them.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $cpam = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        $bank = $this->line($this->courant, '2026-03-18', 5000, 'VIR SEPA CREDIT MUTUEL');
        $allowance = $this->line($this->courant, '2026-03-19', 3000, 'VIR SEPA CPAM IJ', 'benefits');
        $pension = $this->line($this->courant, '2026-03-20', 80000, 'VIR SEPA MSA RETRAITE');
        // Nobody classified the first two; a person said the third is an allowance; the dictionary knows a pension.
        $this->assertSame([null, null, 'benefits', 'pension'], [$cpam->category_id, $bank->category_id, $allowance->category?->code, $pension->category?->code]);
        $march = fn (): array => array_slice(Analysis::totals(Period::month(2026, 3)), 0, 2);
        // 70,00 + 50,00 + 30,00 + 800,00 = 950,00 received, all of it income so far; 100,00 spent.
        $this->assertSame(['income' => 95000, 'expense' => -10000], $march());

        // The sum whose label names the health insurance, and that nobody classified, waits by itself and is proposed for
        // the doctor. Neither the bank whose name holds "MUTUEL", nor what is classified already, is taken for a refund.
        $waiting = collect(Coverage::refunds())->sole();
        $this->assertSame([$cpam->id, 7000, 'none', true, null, HealthPayer::HealthInsurance, $doctor->id, 7000, false], [
            $waiting['line']->id, $waiting['available'], $waiting['classified'], $waiting['pending'], $waiting['payer'], $waiting['guess'],
            $waiting['proposal']['line']->id, $waiting['proposal']['amount'], $waiting['proposal']['exact'],
        ]);
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['Remboursements à associer', '17/03/2026', self::CPAM, 'non classée — sera classée en Santé une fois associée', 'sans doute : Assurance maladie', $this->euros('70,00'), $this->euros('70,00'), '« '.self::DOCTOR.' » du 03/03/2026', 'seule dépense compatible', 'Associer '.$this->euros('70,00')])
            ->assertDontSee('CREDIT MUTUEL')->assertDontSee('CPAM IJ')->assertDontSee('MSA RETRAITE');
        // It is one of the refunds to choose from for the doctor, and says what choosing it will do.
        $page->call('open', $doctor->id)->assertSee('17/03/2026 — '.self::CPAM.' (Courant Alice) —')
            ->assertSee('au plus '.$this->euros('70,00').' — sera classée en Santé une fois associée');
        // Showing it wrote nothing: it is income until a person says otherwise.
        $this->assertSame([0, 0, null, ['income' => 95000, 'expense' => -10000]], [DB::table('reimbursements')->count(), DB::table('health_followups')->count(), $cpam->refresh()->category_id, $march()]);

        // She sets it against the doctor: that is a person saying it is a refund. It takes the category of the expense, by
        // hand, with its version; it is income no longer — 950,00 - 70,00 = 880,00 — and lowers the expenses to 30,00.
        $page->call('attach', $doctor->id, $cpam->id, '70,00')->assertHasNoErrors()->assertSee('Aucun remboursement n\'attend.', false);
        $this->assertSame([$doctor->category_id, 'manual'], [$cpam->refresh()->category_id, $cpam->category_source?->value]);
        $this->assertSame([[null, $this->alice->id], ['manual', $this->alice->id]], DB::table('transaction_versions')->where('transaction_id', $cpam->id)->orderBy('id')->get()->map(fn (object $version) => [$version->category_source, $version->user_id])->all());
        $this->assertSame([['income' => 88000, 'expense' => -3000], [10000, 7000, 3000, 0, 'partial'], HealthPayer::HealthInsurance], [$march(), $this->read($doctor), HealthFollowup::query()->findOrFail($cpam->id)->payer]);
        // The others are what they were.
        $this->assertSame([null, 'benefits', 'pension'], [$bank->refresh()->category_id, $allowance->refresh()->category?->code, $pension->refresh()->category?->code]);
    }

    public function test_setting_a_refund_says_how_many_lines_of_the_same_label_followed(): void
    {
        // 100,00 at the doctor's in March; three transfers of one label from the health insurance that nobody classified:
        // 70,00 in March, 20,00 in April and 900,00 in May — income of their months so far.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $first = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        $this->line($this->courant, '2026-04-14', 2000, self::CPAM);
        $this->line($this->courant, '2026-05-12', 90000, self::CPAM);
        $income = fn (): array => array_map(fn (int $month) => Analysis::totals(Period::month(2026, $month))['income'], [3, 4, 5]);
        $this->assertSame([7000, 2000, 90000], $income());

        // The first is set against the doctor. Saying what it is teaches the two others (R-18), and the notice says so:
        // it no longer tells that no line was changed.
        $page = $this->page($this->alice)->call('attach', $doctor->id, $first->id, '70,00')->assertHasNoErrors()
            ->assertSee($this->euros('70,00').' de « '.self::CPAM.' » associés à « '.self::DOCTOR.' ». Aucune opération n’est créée, et chacune garde son montant et sa date. '
                .'Cette association vaut choix de catégorie fait à la main, gardé dans l’historique des opérations concernées. '
                .'2 autre(s) opération(s) de même libellé ont suivi : une somme reçue ainsi classée en Santé compte comme un remboursement de son mois, non comme un revenu.')
            ->assertDontSee('ni modifiée');
        // What it says is what happened: the two others are refunds of April and of May, no income, and wait to be set
        // against an expense — each proposed for the doctor, of which 100,00 − 70,00 = 30,00 are left.
        $this->assertSame([0, 0, 0], $income());
        $page->assertSeeInOrder(['Remboursements à associer', '12/05/2026', self::CPAM, $this->euros('900,00'), 'Associer '.$this->euros('30,00'), '14/04/2026', self::CPAM, $this->euros('20,00'), 'Associer '.$this->euros('20,00')])
            ->assertDontSee('sera classée en Santé');
    }

    public function test_proposals_at_volume_are_what_the_days_say_and_read_each_day_once(): void
    {
        // Sixty purchases at the pharmacy, one a day from the 1st of December 2025, of 100,01, 100,02 … 100,60. And 120 sums
        // from the health insurance that nobody classified: sixty received today, each of the amount of one purchase, and
        // sixty of 5,00, each received on the day of one purchase.
        $data = function (int $number): array {
            $day = CarbonImmutable::parse('2025-12-01')->addDays($number - 1)->toDateString();

            return [
                ['amount_cents' => -(10000 + $number), 'booked_on' => $day, 'label' => self::PHARMACY],
                ['amount_cents' => 10000 + $number, 'booked_on' => '2026-06-15', 'label' => self::CPAM],
                ['amount_cents' => 500, 'booked_on' => $day, 'label' => self::CPAM],
            ];
        };
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Coverage::refunds();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        // With the first purchase and its two sums only, then with all of them: as many queries, and few of them.
        Transaction::recordMany($this->courant, $data(1));
        $few = $queries();
        Transaction::recordMany($this->courant, array_merge(...array_map($data, range(2, 60))));
        $this->assertSame($few, $queries());
        $this->assertLessThanOrEqual(20, $few);

        // Every date the models make is counted while the proposals are worked out.
        $dates = 0;
        Date::use(function (mixed $date) use (&$dates) {
            $dates++;

            return $date;
        });
        try {
            $rows = Coverage::refunds();
        } finally {
            Date::useDefault();
        }

        // What is expected, from the days alone. A sum received today looks back 180 days, to the 17th of December: the
        // purchases 17 to 60, 44 candidates. The one of its amount is proposed; the sums of the amounts of the purchases 1
        // to 16, paid too long ago, are proposed nothing. A sum of 5,00 received on the day of a purchase has that purchase
        // and those before it as candidates: the first has one — proposed, for 5,00 —, the others several, and no proposal.
        $expected = [];
        foreach (range(1, 60) as $number) {
            $day = CarbonImmutable::parse('2025-12-01')->addDays($number - 1)->toDateString();
            $expected['2026-06-15 '.(10000 + $number)] = [44, $number >= 17 ? [$day, 10000 + $number, 10000 + $number, true] : null];
            $expected[$day.' 500'] = [$number, $number === 1 ? ['2025-12-01', 10001, 500, false] : null];
        }
        $proposed = [];
        foreach ($rows as $row) {
            $proposal = $row['proposal'];
            $proposed[$row['line']->booked_on->toDateString().' '.$row['line']->amount_cents] = [
                $row['candidates'], $proposal === null ? null : [$proposal['line']->booked_on->toDateString(), $proposal['remaining'], $proposal['amount'], $proposal['exact']],
            ];
        }
        ksort($expected);
        ksort($proposed);
        $this->assertCount(120, $rows);
        $this->assertSame($expected, $proposed);
        // 180 lines, whose days are read a few times each — never once for each of the 7 200 pairs of a sum and a purchase.
        $this->assertLessThan(1800, $dates);
    }

    public function test_the_period_bears_on_the_day_of_the_expense_and_the_accounts_on_what_is_read(): void
    {
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $this->line($this->joint, '2026-05-04', -4500, self::PHARMACY);
        Reimbursement::attach($doctor, $this->received('2026-04-17', 7000), 7000);
        $waits = $this->received('2026-05-22', 1200, 'VIR SEPA AMELI');

        // The year: 145,00 paid, 70,00 refunded, 75,00 left.
        $this->page($this->alice)->assertSee('2026')->assertSeeInOrder(['Dépenses de santé payées', $this->euros('145,00'), 'Remboursements reçus', $this->euros('70,00'), 'Reste à charge actuel', $this->euros('75,00')]);
        // March: the doctor, with its refund of April. April: no expense — the refund received then is none.
        $this->page($this->alice, ['periode' => 'custom', 'du' => '2026-03-01', 'au' => '2026-03-31'])
            ->assertSee('Mars 2026')->assertSeeInOrder(['Dépenses de santé payées', $this->euros('100,00'), 'Remboursements reçus', $this->euros('70,00'), 'Reste à charge actuel', $this->euros('30,00')])
            ->assertDontSee(self::PHARMACY);
        $this->page($this->alice, ['periode' => 'custom', 'du' => '2026-04-01', 'au' => '2026-04-30'])
            ->assertSee('Aucune dépense classée en Santé sur cette période.')->assertSeeInOrder(['Dépenses de santé payées', $this->euros('0,00')])
            // A refund that waits shows whatever the period.
            ->assertSeeInOrder(['Remboursements à associer', 'VIR SEPA AMELI', $this->euros('12,00')]);
        // Last month — May —: the pharmacy of the joint account.
        $this->page($this->alice, ['periode' => 'last-month'])->assertSee('Mai 2026')->assertSee(self::PHARMACY)->assertDontSee(self::DOCTOR);
        // A custom period waits for its two days, and says what is wrong with them.
        $this->page($this->alice, ['periode' => 'custom'])->assertSee('Choisissez le premier et le dernier jour de la période.')->assertDontSee('Dépenses de santé payées');
        $this->page($this->alice, ['periode' => 'custom', 'du' => '2026-04-30', 'au' => '2026-04-01'])->assertHasErrors('period')->assertSee('Une période finit le jour où elle commence, ou après.');

        // The joint account alone: the pharmacy, and no refund of her own account.
        $this->page($this->alice)->call('toggleAccount', $this->joint->id)
            ->assertSee('1 compte(s) pris en compte.')
            ->assertSeeInOrder(['Dépenses de santé payées', $this->euros('45,00'), 'Remboursements reçus', $this->euros('0,00'), 'Reste à charge actuel', $this->euros('45,00')])
            ->assertDontSee(self::DOCTOR)->assertDontSee('AMELI')->assertSee('Aucun remboursement n\'attend.', false);
        // Her own account alone: the 12,00 that wait are proposed for the only expense there — the doctor, of which 30,00 are left.
        $own = collect(Coverage::refunds([$this->courant]))->sole();
        $this->assertSame([$waits->id, 1, self::DOCTOR, 3000, 1200, false], [$own['line']->id, $own['candidates'], $own['proposal']['line']->label, $own['proposal']['remaining'], $own['proposal']['amount'], $own['proposal']['exact']]);
        // With every account, the pharmacy of the joint account may be covered too: two expenses, a person chooses.
        $all = collect(Coverage::refunds())->sole();
        $this->assertSame([$waits->id, 2, null], [$all['line']->id, $all['candidates'], $all['proposal']]);
    }

    public function test_a_refund_is_proposed_for_an_expense_only_when_one_stands_out(): void
    {
        // 25,00 received on the 20th of May.
        $refund = $this->received('2026-05-20', 2500);
        $proposal = function (): array {
            $row = collect(Coverage::refunds())->first(fn (array $row) => $row['line']->label === self::CPAM);

            return [$row['candidates'], $row['proposal'] === null ? null : [$row['proposal']['line']->label, $row['proposal']['amount'], $row['proposal']['exact']]];
        };

        // No expense: nothing to propose.
        $this->assertSame([0, null], $proposal());
        $this->page($this->alice)->assertSee('Aucune dépense compatible dans les 180 jours précédents.');
        // One expense, of another amount: the only one there is. 40,00 left, 25,00 available: 25,00 are proposed.
        $first = $this->line($this->courant, '2026-05-02', -4000, 'CARTE DOCTEUR A');
        $this->assertSame([1, ['CARTE DOCTEUR A', 2500, false]], $proposal());
        // Two expenses, neither of exactly the amount: a person chooses.
        $this->line($this->courant, '2026-05-10', -3000, 'CARTE DOCTEUR B');
        $this->assertSame([2, null], $proposal());
        $this->page($this->alice)->assertSee('2 dépenses compatibles : à choisir, depuis la dépense concernée.')->assertDontSee('Associer '.$this->euros('25,00'));
        // A third one, of exactly 25,00: the only one of that amount is proposed.
        $exact = $this->line($this->courant, '2026-05-12', -2500, 'CARTE DOCTEUR C');
        $this->assertSame([3, ['CARTE DOCTEUR C', 2500, true]], $proposal());
        $this->page($this->alice)->assertSeeInOrder(['Remboursements à associer', self::CPAM, '« CARTE DOCTEUR C » du 12/05/2026', 'reste à charge '.$this->euros('25,00'), 'montant identique', 'Associer '.$this->euros('25,00')]);
        // A fourth one, of 25,00 too: two stand out, none is proposed.
        $twin = $this->line($this->courant, '2026-05-14', -2500, 'CARTE DOCTEUR D');
        $this->assertSame([4, null], $proposal());
        $this->page($this->alice)->assertSee('4 dépenses compatibles : à choisir');
        // An expense whose follow-up is over is no candidate; neither is one nothing is left of.
        HealthFollowup::close($twin);
        $this->assertSame([3, ['CARTE DOCTEUR C', 2500, true]], $proposal());
        HealthFollowup::reopen($twin);
        Reimbursement::attach($twin, $this->received('2026-05-15', 2500, 'VIR SEPA AMELI'), 2500);
        $this->assertSame([3, ['CARTE DOCTEUR C', 2500, true]], $proposal());
        // An expense partly covered by this very refund is not proposed for it again: 10,00 of 40,00, 15,00 left of the refund.
        Reimbursement::attach($first, $refund, 1000);
        $this->assertSame([2, null], $proposal());

        // Nothing is ever applied by itself: the person clicks, and the proposal is then a relation like another.
        $this->relation($first, $refund)->undo();
        $this->assertSame([3, ['CARTE DOCTEUR C', 2500, true]], $proposal());
        $before = DB::table('reimbursements')->whereNull('undone_at')->count();
        $this->page($this->alice)->call('attach', $exact->id, $refund->id, '25,00')->assertHasNoErrors()->assertDontSee('Associer '.$this->euros('25,00'));
        $this->assertSame([$before + 1, [2500, 2500, 0, 0, 'full']], [DB::table('reimbursements')->whereNull('undone_at')->count(), $this->read($exact)]);
    }

    public function test_a_proposal_looks_back_180_days_and_follows_the_rule_of_accounts(): void
    {
        // A refund of the 20th of May looks back to the 21st of November: 180 days.
        $this->received('2026-05-20', 2500);
        $candidates = fn (): array => collect(Coverage::refunds())->flatMap(fn (array $row) => [$row['line']->label => $row['candidates']])->all();
        $this->line($this->courant, '2025-11-20', -2500, self::PHARMACY);
        $this->line($this->courant, '2026-05-21', -2500, self::PHARMACY);
        $this->assertSame([self::CPAM => 0], $candidates());
        $this->line($this->courant, '2025-11-21', -3100, self::PHARMACY);
        $this->line($this->courant, '2026-05-20', -3200, self::PHARMACY);
        $this->assertSame([self::CPAM => 2], $candidates());
        // A joint expense may be covered by a refund of her own account: three candidates.
        $this->line($this->joint, '2026-05-06', -3300, self::PHARMACY);
        $this->assertSame([self::CPAM => 3], $candidates());

        // A refund received on the joint account is proposed for joint expenses only: one candidate, never her private ones.
        $shared = $this->line($this->joint, '2026-05-20', 3300, 'VIR SEPA AMELI', 'health.care');
        $this->assertSame(['VIR SEPA AMELI' => 1, self::CPAM => 3], $candidates());
        $row = collect(Coverage::refunds())->first(fn (array $row) => $row['line']->id === $shared->id);
        $this->assertSame([$this->joint->id, 3300, true], [$row['proposal']['line']->account_id, $row['proposal']['amount'], $row['proposal']['exact']]);
        // And the refunds she may choose for a private expense never include the one of the joint account.
        $private = collect($this->coverage()['rows'])->first(fn (array $row) => $row['paid'] === 3200);
        $this->assertSame([self::CPAM], array_map(fn (array $choice) => $choice['line']->label, Coverage::attachable($private)));
    }

    public function test_after_attaching_the_expense_and_its_dissociation_are_one_click_away(): void
    {
        // December's expense, refunded in January: from the year 2026, the expense is not on the page.
        $december = $this->line($this->courant, '2025-12-20', -4000, self::DOCTOR);
        $january = $this->received('2026-01-08', 4000);
        $page = $this->page($this->alice)->assertDontSee('Remboursements de «')
            ->call('attach', $december->id, $january->id, '40,00')->assertHasNoErrors()
            ->assertSet('openId', $december->id)
            // The link shows that day, the expense open, with its « Dissocier »; the period of the page is left as it was.
            ->assertSeeHtml('<a href="'.e(route('health', ['periode' => 'custom', 'du' => '2025-12-20', 'au' => '2025-12-20', 'detail' => $december->id])).'#detail">Voir la dépense, et dissocier si besoin</a>')
            ->assertSet('period', 'this-year');
        $this->page($this->alice, ['periode' => 'custom', 'du' => '2025-12-20', 'au' => '2025-12-20', 'detail' => $december->id])
            ->assertSeeInOrder(['Remboursements de « '.self::DOCTOR.' »', self::CPAM, $this->euros('40,00'), 'pris en compte', 'Dissocier le remboursement'])
            ->assertSeeHtml('wire:confirm="Dissocier ce remboursement de la dépense ? Le montant associé redevient à associer. Ce n\'est pas une annulation : les deux opérations gardent leur montant, leur date et leur catégorie."');

        // Within the period, the expense opens on the page itself; a refusal opens nothing and leads nowhere.
        $march = $this->line($this->courant, '2026-03-03', -1000, self::PHARMACY);
        $refund = $this->received('2026-03-17', 1500, 'VIR SEPA MUTUELLE');
        $page->call('attach', $march->id, $refund->id, '20,00')->assertHasErrors('health')->assertSet('openId', $december->id)
            ->assertSet('noticeHref', null)->assertDontSee('Voir la dépense, et dissocier si besoin');
        $page->call('attach', $march->id, $refund->id, '10,00')->assertHasNoErrors()->assertSet('openId', $march->id)
            ->assertSeeHtml('<a href="#detail">Voir la dépense, et dissocier si besoin</a>')
            ->assertSeeInOrder(['Remboursements de « '.self::PHARMACY.' »', 'VIR SEPA MUTUELLE', $this->euros('10,00'), 'Dissocier le remboursement']);
        // The expense with a refund set against it says where to dissociate it; the others, where to attach one.
        $this->line($this->courant, '2026-04-04', -900, self::PHARMACY);
        $page->call('open', $march->id)->assertSeeHtml('>Associer ou dissocier</button>')->assertSeeHtml('>Associer un remboursement</button>');
        $this->assertSame([4000, 1000], DB::table('reimbursements')->whereNull('undone_at')->orderBy('amount_cents', 'desc')->pluck('amount_cents')->all());
    }

    public function test_the_link_to_the_expense_just_attached_leaves_with_the_period_or_the_accounts_it_was_written_for(): void
    {
        // « #detail » leads to the expense on the page as it stands: once the days or the accounts shown change, the
        // expense may no longer be listed, and the link would lead nowhere (counter-check of REC-005, 2026-12-19).
        $march = $this->line($this->courant, '2026-03-03', -1000, self::PHARMACY);
        $refund = $this->received('2026-03-17', 1000);
        $attached = fn () => $this->page($this->alice, ['periode' => 'custom', 'du' => '2026-03-01', 'au' => '2026-03-31'])
            ->call('attach', $march->id, $refund->id, '10,00')->assertHasNoErrors()->assertSet('noticeHref', '#detail');

        foreach ([['from', '2026-03-10'], ['to', '2026-03-02'], ['period', 'this-year']] as [$property, $value]) {
            $attached()->set($property, $value)->assertSet('noticeHref', null)->assertSet('noticeMore', null)
                ->assertDontSee('Voir la dépense, et dissocier si besoin')->assertSee('associés à');
        }
        $attached()->call('toggleAccount', $this->courant->id)->assertSet('noticeHref', null)->assertDontSee('Voir la dépense, et dissocier si besoin');
        // Opening another expense or answering anything else removes it too, as before; nothing else does.
        $attached()->set('allExpenses', true)->assertSet('noticeHref', '#detail');
    }

    public function test_what_a_browser_never_sends_is_answered_like_nothing(): void
    {
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->received('2026-03-17', 7000);
        $relation = Reimbursement::attach($doctor, $refund, 6000);
        $this->actingAs($this->bob);
        $bobs = $this->line($this->bobCourant, '2026-03-05', -2000, self::PHARMACY);
        $this->actingAs($this->alice);
        $state = fn (): string => DB::table('reimbursements')->orderBy('id')->get()->toJson().DB::table('health_followups')->orderBy('transaction_id')->get()->toJson().DB::table('transactions')->orderBy('id')->get()->toJson();
        $before = $state();

        // Identifiers that are none, that name nothing, or that name a line of someone else: "not found", each time.
        $unknown = '00000000-0000-4000-8000-000000000000';
        foreach (['abc', '', $unknown, $bobs->id, "\xff", $doctor->id.'x', '1 or 1=1'] as $forged) {
            foreach ([['attach', [$forged, $refund->id, '1,00']], ['attach', [$doctor->id, $forged, '1,00']], ['undo', [$forged]], ['setPayer', [$forged, 'mutual']], ['expect', [$forged]], ['close', [$forged]], ['reopen', [$forged]]] as [$action, $arguments]) {
                $this->page($this->alice)->call($action, ...$arguments)->assertNotFound();
            }
            // Opened by a click, by a forged update or by the address, such an identifier shows nothing.
            $this->page($this->alice)->call('open', $forged)->assertOk()->assertDontSee('Remboursements de «');
            $this->page($this->alice, ['detail' => $forged])->assertOk()->assertDontSee('Remboursements de «');
            if (mb_check_encoding($forged, 'UTF-8')) {   // a request body is JSON: it cannot carry anything else
                $this->page($this->alice)->set('openId', $forged)->assertOk()->assertDontSee('Remboursements de «');
            }
        }
        // An identifier of the wrong kind is no better: a relation is no line, a line is no relation, a refund is no expense.
        $this->page($this->alice)->call('undo', $doctor->id)->assertNotFound();
        $this->page($this->alice)->call('attach', $relation->id, $refund->id, '1,00')->assertNotFound();
        $this->page($this->alice)->call('setPayer', $refund->id, 'cpam')->assertNotFound();
        $this->page($this->alice)->call('setPayer', $doctor->id, 'mutual')->assertHasErrors('health')->assertSee('Un organisme se donne à une somme reçue');
        $this->page($this->alice)->call('close', $refund->id)->assertHasErrors('health')->assertSee('Seule une dépense de santé se suit ainsi');
        $this->page($this->alice)->call('attach', $refund->id, $doctor->id, '1,00')->assertHasErrors('health')->assertSee('Seule une dépense');

        // Amounts that are none: refused on the page, never rounded, never guessed.
        foreach (['', 'abc', '1e3', '10,999', '99999999999999999999', '12 34', '١٢'] as $amount) {
            $this->page($this->alice)->call('attach', $doctor->id, $refund->id, $amount)->assertHasErrors('health')->assertSee('Montant invalide');
            $this->page($this->alice)->set('form.expected', $amount === '' ? 'x' : $amount)->call('expect', $doctor->id)->assertHasErrors('health');
        }
        // Amounts beyond what the rules allow: more than was received, more than is left, nothing, less than nothing.
        $this->page($this->alice)->call('attach', $doctor->id, $refund->id, '70,01')->assertHasErrors('health')->assertSee('n’a que '.$this->euros('70,00').' de disponible');
        $this->page($this->alice)->call('attach', $doctor->id, $refund->id, '0')->assertHasErrors('health')->assertSee('strictement positif');
        $this->page($this->alice)->call('attach', $doctor->id, $refund->id, '-5,00')->assertHasErrors('health')->assertSee('strictement positif');
        $this->page($this->alice)->set('form.expected', '-5,00')->call('expect', $doctor->id)->assertHasErrors('health')->assertSee('Un remboursement attendu est un montant positif, ou rien.');

        // Every public property, forged: the form as anything but texts, a detail, a period, days and accounts that are none.
        $page = $this->page($this->alice)->set('openId', $doctor->id);
        $page->set('form', ['refund' => ['x'], 'amount' => ['y'], 'expected' => ['z']])->call('attachChosen')->assertHasErrors('health')->assertSee('Choisissez le remboursement à associer.');
        $page->set('form', ['refund' => $refund->id, 'amount' => 7])->call('attachChosen')->assertHasErrors('health')->assertSee('Montant invalide');
        $page->set('form', [])->call('attachChosen')->assertHasErrors('health');
        $page->set('form.refund', $bobs->id)->assertSet('form.amount', '')->set('form.amount', '1,00')->call('attachChosen')->assertNotFound();
        $this->page($this->alice)->set('openId', $bobs->id)->set('form', ['refund' => $refund->id, 'amount' => '1,00'])->call('attachChosen')->assertNotFound();
        $this->page($this->alice)->set('openId', '')->set('form', ['refund' => $refund->id, 'amount' => '1,00'])->call('attachChosen')->assertNotFound();
        $this->page($this->alice)->set('period', 'whatever')->assertOk()->assertSee('2026')->assertSee(self::DOCTOR);
        $this->page($this->alice)->set('period', 'custom')->set('from', '2026-02-30')->set('to', 'demain')->assertOk()->assertSee('Choisissez le premier et le dernier jour');
        $this->page($this->alice)->set('accounts', 'abc,'.$this->bobCourant->id.','.$unknown)->assertOk()->assertSee(self::DOCTOR)->assertDontSee('Courant Bob');
        $this->page($this->alice)->call('toggleAccount', $this->bobCourant->id)->assertOk()->assertSee(self::DOCTOR)->assertDontSee('Courant Bob');
        $this->page($this->alice)->set('notice', '<script>alert(1)</script>')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
        // Values of another kind than text: numbers are read as texts that name nothing; a property left without
        // a value is "not found"; and the framework itself turns away a list sent for a text (page expired).
        foreach (['period', 'from', 'to', 'accounts', 'openId'] as $property) {
            $this->page($this->alice)->set($property, 7)->assertOk()->assertSee(self::DOCTOR);
            $this->page($this->alice)->set($property, true)->assertOk();
            $this->page($this->alice)->set($property, null)->assertNotFound();
        }
        foreach (['form', 'form.refund', 'form.amount', 'form.expected'] as $property) {
            $this->page($this->alice)->set('openId', $doctor->id)->set($property, null)->assertNotFound();
        }
        $this->page($this->alice)->set('notice', null)->assertOk();
        // Where the notice leads is written by the page alone: a browser that sends it is turned away.
        foreach (['noticeHref' => 'javascript:alert(1)', 'noticeMore' => 'Cliquez ici'] as $property => $forged) {
            $this->assertThrows(fn () => $this->page($this->alice)->set($property, $forged), CannotUpdateLockedPropertyException::class);
        }
        config(['app.debug' => false]);
        foreach (['period', 'from', 'to', 'accounts', 'openId', 'notice'] as $property) {
            $this->page($this->alice)->set($property, ['x'])->assertStatus(419);
        }
        $this->page($this->alice)->set('form', 'x')->assertStatus(419);
        config(['app.debug' => true]);
        // A page that never existed for these addresses either.
        $this->page($this->alice, ['periode' => "\xff", 'du' => "\xc3\x28", 'au' => 'hier', 'comptes' => "\xff,abc", 'detail' => "\xff"])->assertOk()->assertSee(self::DOCTOR);
        $this->page($this->alice, ['periode' => 'custom', 'du' => '0000-00-00', 'au' => '9999-99-99', 'detail' => $bobs->id])->assertOk()->assertDontSee('Remboursements de «');
        $this->actingAs($this->alice)->get('/sante?periode[]=x&du[]=1&au[]=2&comptes[]=3&detail[]=4')->assertOk()->assertSee(self::DOCTOR);
        $this->actingAs($this->alice)->get('/sante?periode=&du=&au=&comptes=&detail=')->assertOk()->assertSee(self::DOCTOR);
        $this->actingAs($this->alice)->get('/sante?detail='.$bobs->id.'&comptes='.$this->bobCourant->id)->assertOk()->assertDontSee('Courant Bob')->assertDontSee('Remboursements de «');

        // None of this wrote anything.
        $this->assertSame($before, $state());
        $this->assertSame([10000, 6000, 4000, 0, 'partial'], $this->read($doctor));
    }

    public function test_an_amount_at_the_limit_of_what_is_entered_breaks_nothing(): void
    {
        $limit = 99999999999999999;   // 999 999 999 999 999,99: the most a field takes
        $expense = $this->line($this->courant, '2026-05-02', -$limit, self::DOCTOR);
        $refund = $this->received('2026-05-20', $limit);
        $this->line($this->courant, '2026-05-03', -$limit, self::PHARMACY);

        // Two such expenses: 1 999 999 999 999 999,98 paid. The refund is proposed for neither: both are of its amount.
        $page = $this->page($this->alice)->assertOk()
            ->assertSeeInOrder(['Dépenses de santé payées', $this->euros('1 999 999 999 999 999,98'), 'Reste à charge actuel', $this->euros('1 999 999 999 999 999,98')])
            ->assertSee('2 dépenses compatibles : à choisir');
        // Set whole, as the page itself would send the amount.
        $page->call('open', $expense->id)->set('form.refund', $refund->id)->assertSet('form.amount', "999\u{202F}999\u{202F}999\u{202F}999\u{202F}999,99")
            ->call('attachChosen')->assertHasNoErrors()
            ->assertSeeInOrder(['Remboursements reçus', $this->euros('999 999 999 999 999,99'), 'Reste à charge actuel', $this->euros('999 999 999 999 999,99')]);
        $this->assertSame([$limit, $limit, 0, 0, 'full'], $this->read($expense));
        // One cent more than a field takes is no amount; the limit itself is noted as expected like any other.
        $page->call('attach', $expense->id, $refund->id, '9999999999999999,99')->assertHasErrors('health')->assertSee('Montant invalide');
        $page->set('form.expected', '999999999999999,99')->call('expect', $expense->id)->assertHasNoErrors();
        $this->assertSame($limit, HealthFollowup::query()->findOrFail($expense->id)->expected_cents);
        // The refund cannot shrink under what is set against the expense, and says so without breaking.
        $this->assertStringContainsString($this->euros('999 999 999 999 999,99'), $this->refusal(fn () => $refund->fresh()->update(['amount_cents' => $limit - 1])));
        foreach (['/', '/sante', '/sante?periode=last-month&detail='.$expense->id, '/transactions', '/analyses'] as $address) {
            $this->actingAs($this->alice)->get($address)->assertOk();
        }
        Livewire::actingAs($this->alice)->withQueryParams(['periode' => 'last-month'])->test(Dashboard::class)->assertOk()
            ->assertSeeInOrder(['Reste à charge santé', $this->euros('999 999 999 999 999,99')]);
    }

    public function test_wide_tables_scroll_inside_their_frame_and_never_widen_the_page(): void
    {
        // An expense with its detail open and a refund that waits: the two wide tables of the page and, inside the first,
        // the refunds of the expense that is open — each in a frame that scrolls.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        Reimbursement::attach($doctor, $this->received('2026-03-17', 7000), 5000);
        $html = (string) $this->actingAs($this->alice)->get('/sante?detail='.$doctor->id)->assertOk()->getContent();
        $this->assertSame([3, 3, 3], [substr_count($html, '<table'), preg_match_all(self::FRAME, $html), preg_match_all('/<\/table>\s*<\/div>/', $html)]);
        $this->assertStringContainsString('.scroll { position: relative; overflow-x: auto; }', (string) file_get_contents(public_path('css/app.css')));
    }

    public function test_the_home_page_shows_what_is_left_to_pay_for_health(): void
    {
        // March: 100,00 at the doctor's, 70,00 back; 45,00 at the pharmacy from the joint account. And 38,00 of premium
        // paid to the mutual insurance each month since January: a health expense of the bank side, no care to follow.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $this->line($this->joint, '2026-03-12', -4500, self::PHARMACY);
        foreach (['2026-01-06', '2026-02-06', '2026-03-06'] as $day) {
            $this->assertSame('health.insurance', $this->line($this->courant, $day, -3800, 'PRLV SEPA MUTUELLE DES LACS')->category?->code);
        }
        Reimbursement::attach($doctor, $this->received('2026-04-17', 7000), 7000);
        $dashboard = fn (array $query) => Livewire::actingAs($this->alice)->withQueryParams($query)->test(Dashboard::class);
        $march = ['periode' => 'custom', 'du' => '2026-03-01', 'au' => '2026-03-31'];

        // 100,00 - 70,00 + 45,00 = 75,00 left for the expenses of March, with the way to the page that details them.
        $dashboard($march)->assertSeeInOrder(['Alertes ouvertes', 'Reste à charge santé', $this->euros('75,00'), 'remboursements reçus déduits', 'Santé et remboursements'])
            ->assertSeeHtml('/sante?periode=custom&amp;du=2026-03-01&amp;au=2026-03-31"');
        // On her own account alone: 30,00; and the link keeps the accounts.
        $dashboard($march + ['comptes' => $this->courant->id])->assertSeeInOrder(['Reste à charge santé', $this->euros('30,00')])
            ->assertSeeHtml('/sante?periode=custom&amp;du=2026-03-01&amp;au=2026-03-31&amp;comptes='.$this->courant->id.'"');
        // April paid no medical expense: nothing is left to pay, whatever was received then.
        $dashboard(['periode' => 'custom', 'du' => '2026-04-01', 'au' => '2026-04-30'])->assertSeeInOrder(['Reste à charge santé', $this->euros('0,00')]);
        // The page reads the same figure under that link, and says where the premiums are.
        $this->page($this->alice, $march + ['comptes' => $this->courant->id])->assertSeeInOrder(['Dépenses de santé payées', $this->euros('100,00'), 'Reste à charge actuel', $this->euros('30,00')])
            ->assertSee('Les cotisations de mutuelle ne sont pas des soins : elles ne sont pas suivies ici, mais restent des dépenses de santé dans les analyses.', false)
            ->assertDontSee('PRLV SEPA MUTUELLE')->assertDontSee($this->euros('38,00'));
        // January paid a premium and no care: nothing to follow, nothing left to pay — while the bank side counts its 38,00 of health.
        $dashboard(['periode' => 'custom', 'du' => '2026-01-01', 'au' => '2026-01-31'])->assertSeeInOrder(['Dépenses effectuées', $this->euros('38,00'), 'Reste à charge santé', $this->euros('0,00')]);
        // Over the year: 100,00 - 70,00 + 45,00 = 75,00 left, none of the 114,00 of premiums in it.
        $this->assertSame(['paid' => 14500, 'refunded' => 7000, 'remaining' => 7500, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0], $this->coverage()['totals']);
        $this->actingAs($this->alice)->get('/')->assertOk()->assertSee('Reste à charge santé');
    }
}
