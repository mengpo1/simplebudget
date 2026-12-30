<?php

namespace Tests\Feature\Recurring;

use App\Enums\AlertState;
use App\Enums\RecurrenceState;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Alerts;
use App\Livewire\Dashboard;
use App\Livewire\Recurrences;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Category;
use App\Models\Household;
use App\Models\Recurrence;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The screens of LOT-05 as their readers use them (docs/FINANCE.md R-22 to R-27; DF-021, DF-023;
 * INV-18): fixed charges and subscriptions proposed, decided and followed; alerts read and answered;
 * exceptional expenses marked; the dashboard that sums it up — and nothing of anybody else, whatever
 * identifier is sent. Synthetic register read on 15 June 2026; amounts are worked out by hand and
 * written as a reader sees them, thin spaces included.
 */
class RecurringPagesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private User $carol;

    private Account $checking;

    private Account $joint;

    private Account $bobChecking;

    /** @var array<string, list<Transaction>> */
    private array $paid = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-31')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(300000, '2026-01-31')->create(['name' => 'Compte commun']);
        $this->bobChecking = Account::factory()->ownedBy($this->bob)->opening(50000, '2026-01-31')->create(['name' => 'Courant Bob']);

        $this->actingAs($this->alice);
        // A subscription at 13,49 since February, 14,99 in June; electricity for another amount each month; a salary in May.
        $this->paid['streamflix'] = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-02-05' => -1349, '2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1499]);
        $this->paid['electra'] = $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-03-12' => -6137, '2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -7090]);
        $this->paid['salary'] = $this->pay($this->checking, 'VIR SEPA EMPLOYEUR EXEMPLE', ['2026-05-28' => 250000]);
        // A shop: seven payments, median 70,00 and highest 150,00 (in January), then 160,00 on the 13th of June.
        $this->paid['shop'] = $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-01-10' => -3500, '2026-01-24' => -15000, '2026-02-07' => -6000, '2026-02-28' => -8000, '2026-03-21' => -12000, '2026-04-11' => -4500, '2026-05-23' => -7000, '2026-06-13' => -16000]);
        // The rent, on the joint account.
        $this->paid['rent'] = $this->pay($this->joint, 'PRLV SEPA BAILLEUR EXEMPLE', ['2026-03-05' => -78000, '2026-04-06' => -78000, '2026-05-05' => -78000, '2026-06-05' => -78000]);
        $this->actingAs($this->bob);
        $this->paid['gym'] = $this->pay($this->bobChecking, 'PRLV SEPA SALLE ZEN', ['2026-04-03' => -2990, '2026-05-04' => -2990, '2026-06-03' => -2990]);
        $this->actingAs($this->alice);
    }

    /**
     * @param  array<string, int>  $payments  day => cents
     * @return list<Transaction>
     */
    private function pay(Account $account, string $label, array $payments): array
    {
        $lines = [];
        foreach ($payments as $day => $cents) {
            $lines[] = Transaction::factory()->on($account)->create(['booked_on' => $day, 'amount_cents' => $cents, 'label' => $label]);
        }

        return $lines;
    }

    /** An amount as the pages print it: "1 234,56 €". */
    private function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /**
     * @param  array<string, string>  $query
     */
    private function charges(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Recurrences::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function alertsPage(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Alerts::class);
    }

    private function recurrence(string $key): Recurrence
    {
        return Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('label_key', $key)->sole();
    }

    public function test_what_waits_comes_first_and_a_recent_rise_names_nothing_of_another_member(): void
    {
        // Bob's gym goes from 29,90 to 34,90 on his private account in July; Alice's subscription from 13,49 to 14,99 in June.
        $this->travelTo(CarbonImmutable::parse('2026-07-10 12:00'));
        $this->actingAs($this->bob);
        $this->pay($this->bobChecking, 'PRLV SEPA SALLE ZEN', ['2026-07-03' => -3490]);
        $this->charges($this->bob)->call('confirm', $this->recurrence('SALLE ZEN')->id, 'subscription')->assertHasNoErrors();
        $page = $this->charges($this->alice)->call('confirm', $this->recurrence('STREAMFLIX')->id, 'subscription')->assertHasNoErrors();

        // Alice: the proposals first, then her rise, then what is followed — with what was really paid over twelve months
        // (4 × 13,49 + 14,99) beside the estimated equivalent.
        $page->assertSeeInOrder(['À confirmer (2)', 'Hausses de prix récentes (1)', 'Streamflix', '05/06/2026', $this->euros('13,49'), $this->euros('14,99'), '+'.$this->euros('1,50'), 'Ce qui est suivi',
            'Streamflix', $this->euros('14,99'), $this->euros('68,95'), $this->euros('14,99').' par mois', 'soit '.$this->euros('179,88').' par an'])
            ->assertSeeHtml('Abonnements <span class="count">1</span>')->assertDontSee('Salle Zen')->assertDontSee($this->euros('34,90'));
        // The fixed-charge view also lists confirmed subscriptions and their rises.
        $page->set('view', 'fixed')->assertSee('Hausses de prix récentes (1)')->assertSee('Streamflix');

        // Bob: his rise, nothing of Alice's private account.
        $this->charges($this->bob)->assertSeeInOrder(['Hausses de prix récentes (1)', 'Salle Zen', '03/07/2026', $this->euros('29,90'), $this->euros('34,90'), '+'.$this->euros('5,00')])
            ->assertDontSee('Streamflix')->assertDontSee($this->euros('68,95'));

        // A rise older than three months leaves the head of the page, and stays in the detail of its payments.
        $this->travelTo(CarbonImmutable::parse('2026-09-10 12:00'));
        $this->charges($this->alice)->assertDontSee('Hausses de prix récentes');
    }

    public function test_a_rise_is_said_at_the_head_of_the_page_as_its_alert_is_raised(): void
    {
        // 10,00 then 12,00 twice, then 11,00: the rise of April still stands — what is paid is more than the old price.
        $this->pay($this->checking, 'PRLV SEPA JOURNAL EXEMPLE', ['2026-02-10' => -1000, '2026-03-10' => -1000, '2026-04-10' => -1200, '2026-05-11' => -1200, '2026-06-10' => -1100]);
        // 10,00 twice, 12,00 once, then 9,00: less than the old price — no rise any more.
        $this->pay($this->checking, 'PRLV SEPA REVUE EXEMPLE', ['2026-02-01' => -1000, '2026-03-02' => -1000, '2026-04-01' => -1000, '2026-05-01' => -1200, '2026-06-01' => -900]);
        $page = $this->charges($this->alice);
        foreach (['JOURNAL EXEMPLE', 'REVUE EXEMPLE'] as $key) {
            $page->call('confirm', $this->recurrence($key)->id, 'subscription')->assertHasNoErrors();
        }
        // The prices of what is followed are watched at the next detection.
        $page->call('detect')->assertHasNoErrors();

        $page->assertSeeInOrder(['Hausses de prix récentes (1)', 'Journal Exemple', '10/04/2026', $this->euros('10,00'), $this->euros('12,00'), '+'.$this->euros('2,00'), 'Ce qui est suivi'])
            ->assertDontSeeHtml('wire:key="rise-'.$this->recurrence('REVUE EXEMPLE')->id.'"');
        // The same as the alerts: one rise for the newspaper, none for the review.
        $this->assertSame(['Journal Exemple'], Alert::query()->where('type', 'price_increase')->get()->map(fn (Alert $alert) => $alert->recurrence?->name)->all());

        // Ninety days after it, the rise leaves the head of the page, as its alert stops being raised.
        $this->travelTo(CarbonImmutable::parse('2026-07-09 12:00'));
        $this->charges($this->alice)->assertSee('Hausses de prix récentes (1)');
        $this->travelTo(CarbonImmutable::parse('2026-07-10 12:00'));
        $this->charges($this->alice)->assertDontSee('Hausses de prix récentes');
    }

    public function test_the_rises_at_the_head_follow_r24_and_change_no_alert(): void
    {
        // Durable: 10,00 twice, then 12,00 twice. One-off: 12,00 once, then back to 10,00. Back to the old price after a
        // durable rise. To follow: Streamflix, 14,99 once on 5 June after 13,49.
        $this->pay($this->checking, 'PRLV SEPA DURABLE EXEMPLE', ['2026-02-10' => -1000, '2026-03-10' => -1000, '2026-04-10' => -1200, '2026-05-11' => -1200]);
        $this->pay($this->checking, 'PRLV SEPA PONCTUEL EXEMPLE', ['2026-02-16' => -1000, '2026-03-16' => -1000, '2026-04-15' => -1200, '2026-05-15' => -1000]);
        $this->pay($this->checking, 'PRLV SEPA RETOUR EXEMPLE', ['2026-01-20' => -1000, '2026-02-20' => -1000, '2026-03-20' => -1200, '2026-04-20' => -1200, '2026-05-20' => -1000]);
        $page = $this->charges($this->alice);
        foreach (['DURABLE EXEMPLE', 'PONCTUEL EXEMPLE', 'RETOUR EXEMPLE', 'STREAMFLIX'] as $key) {
            $page->call('confirm', $this->recurrence($key)->id, 'subscription')->assertHasNoErrors();
        }
        $page->call('detect')->assertHasNoErrors();

        $page->assertSeeInOrder(['Hausses de prix récentes (2)', 'Streamflix', '05/06/2026', 'à suivre : aucun paiement suivant au même montant',
            'Durable Exemple', '10/04/2026', $this->euros('10,00'), $this->euros('12,00'), '+'.$this->euros('2,00'), 'durable : le paiement suivant a répété ce montant', 'Ce qui est suivi']);
        foreach (['PONCTUEL EXEMPLE', 'RETOUR EXEMPLE'] as $key) {
            $page->assertDontSeeHtml('wire:key="rise-'.$this->recurrence($key)->id.'"');
        }
        $risen = fn () => Alert::query()->where('type', 'price_increase')->get()->map(fn (Alert $alert) => $alert->recurrence?->name)->sort()->values()->all();
        $this->assertSame(['Durable Exemple', 'Streamflix'], $risen());

        // Reading the card, in every view, changes no alert.
        $alerts = fn () => Alert::query()->orderBy('id')->get(['id', 'type', 'state', 'fingerprint', 'occurred_on', 'updated_at'])->toArray();
        $before = $alerts();
        foreach (array_keys(Recurrences::VIEWS) as $view) {
            $this->charges($this->alice)->set('view', $view);
        }
        $this->assertSame($before, $alerts());

        // Ninety days after 5 June, bound included, the rise is still at the head; ninety-one days after, it leaves it —
        // while its alert, raised by the detection, stays open until somebody answers it.
        $this->travelTo(CarbonImmutable::parse('2026-09-03 12:00'));
        $this->charges($this->alice)->assertSeeInOrder(['Hausses de prix récentes (1)', 'Streamflix', '05/06/2026']);
        $this->travelTo(CarbonImmutable::parse('2026-09-04 12:00'));
        $this->charges($this->alice)->assertDontSee('Hausses de prix récentes');
        $this->assertContains('Streamflix', $risen());
        $this->assertSame('open', Alert::query()->where('type', 'price_increase')->get()->first(fn (Alert $alert) => $alert->recurrence?->name === 'Streamflix')->state->value);
    }

    public function test_the_alerts_to_handle_come_before_the_history(): void
    {
        $page = $this->alertsPage($this->alice);
        $first = Alert::query()->where('state', 'open')->orderBy('occurred_on')->first();
        $page->call('decide', $first->id, 'handled')->assertHasNoErrors()->set('state', 'all')
            ->assertSeeInOrder(['Les alertes à traiter', 'À traiter', 'à traiter', 'Historique', 'traitée']);
        $this->assertStringContainsString('aria-pressed="true">Toutes les alertes', $page->html());
    }

    public function test_recurring_expenses_are_proposed_then_decided_by_a_person(): void
    {
        // Opening the page works out what is due: three proposals for Alice, none of them Bob's.
        $page = $this->charges($this->alice)
            ->assertSee('À confirmer (3)')
            ->assertSeeInOrder(['Electra Energie', 'mensuelle', '4 paiement(s)', $this->euros('70,90'), 'variables'])
            ->assertSeeInOrder(['Bailleur Exemple', 'Compte commun', 'mensuelle', $this->euros('780,00'), 'à peu près constants'])
            ->assertSeeInOrder(['Streamflix', 'mensuelle', '5 paiement(s)', $this->euros('14,99'), 'à peu près constants'])
            ->assertDontSee('Salle Zen')->assertDontSee('Hyper Du Centre')->assertDontSee('Employeur')
            ->assertSee('Rien à afficher ici');
        // Only the accounts she reads were worked out: Bob's own account waits for Bob.
        $this->assertSame(['BAILLEUR EXEMPLE' => 'proposed', 'ELECTRA ENERGIE' => 'proposed', 'STREAMFLIX' => 'proposed'], DB::table('recurrences')->orderBy('label_key')->pluck('state', 'label_key')->all());
        $this->assertSame([null, '2026-06-15'], [DB::table('accounts')->where('id', $this->bobChecking->id)->value('detected_on'), DB::table('accounts')->where('id', $this->checking->id)->value('detected_on')]);

        // Each proposal takes the nature a person gives it.
        $streamflix = $this->recurrence('STREAMFLIX');
        $page->call('confirm', $streamflix->id, 'subscription')->assertHasNoErrors()
            ->assertSee('« Streamflix » est suivie comme abonnement : ses paiements comptent dans le reste à vivre.')
            ->assertSee('À confirmer (2)')
            // One payment of 14,99 a month comes to 179,88 a year: equivalents, said to be estimates.
            ->assertSeeInOrder(['Streamflix', 'abonnement', 'mensuelle', $this->euros('14,99'), '05/06/2026', $this->euros('14,99'), $this->euros('179,88'), 'actif'])
            ->assertSee('charges fixes '.$this->euros('14,99').', dont abonnements '.$this->euros('14,99'))
            ->assertSee('ni un paiement, ni une prévision');
        $page->call('confirm', $this->recurrence('BAILLEUR EXEMPLE')->id, 'fixed')->assertSee('comme charge fixe : ses paiements comptent dans le reste à vivre.');
        $page->call('confirm', $this->recurrence('ELECTRA ENERGIE')->id, 'both')->assertDontSee('À confirmer')
            ->assertSeeInOrder(['Electra Energie', 'abonnement · montant variable', $this->euros('70,90'), $this->euros('70,90'), $this->euros('850,80')])
            ->assertSee('charges fixes '.$this->euros('865,89').', dont abonnements '.$this->euros('85,89'));
        $this->assertSame([[true, true], [true, false], [true, true]], array_map(fn (string $key) => [$this->recurrence($key)->fixed_charge, $this->recurrence($key)->subscription], ['STREAMFLIX', 'BAILLEUR EXEMPLE', 'ELECTRA ENERGIE']));
        // The alerts that proposed them are answered with them, by the same person.
        $this->assertSame(3, Alert::query()->whereIn('type', ['recurrence', 'subscription'])->where('state', 'confirmed')->where('decided_by', $this->alice->id)->count());
        // Nothing was written in the register.
        $this->assertSame(25, DB::table('transactions')->count());

        // Views: what is a fixed charge, what is a subscription.
        $page->set('view', 'fixed')->assertSee('Bailleur Exemple')->assertSee('Electra Energie')->assertSee('Streamflix');
        $page->set('view', 'subscriptions')->assertSee('Streamflix')->assertSee('Electra Energie')->assertDontSee('Bailleur Exemple');

        // The follow-up stops without losing anything, and resumes.
        $page->set('view', '')->call('stop', $this->recurrence('BAILLEUR EXEMPLE')->id)->assertSee('Le suivi de « Bailleur Exemple » est arrêté')
            ->assertDontSee('Compte commun');
        $this->assertSame(['stopped', '2026-06-15'], [$this->recurrence('BAILLEUR EXEMPLE')->state->value, $this->recurrence('BAILLEUR EXEMPLE')->stopped_on->toDateString()]);
        $page->set('view', 'stopped')->assertSeeInOrder(['Bailleur Exemple', 'terminé', 'Reprendre le suivi'])->assertDontSee('Streamflix');
        $page->call('resume', $this->recurrence('BAILLEUR EXEMPLE')->id)->assertSee('de nouveau suivie');
        $this->assertSame([RecurrenceState::Confirmed, null, true], [$this->recurrence('BAILLEUR EXEMPLE')->state, $this->recurrence('BAILLEUR EXEMPLE')->stopped_on, $this->recurrence('BAILLEUR EXEMPLE')->fixed_charge]);

        // "This is no recurring expense": refused, kept, never proposed again; a person may take that back.
        $page->call('reject', $this->recurrence('ELECTRA ENERGIE')->id)->assertSee('« Electra Energie » est refusée');
        // Detections asked for again on her two accounts: what was refused stays refused.
        $page->call('detect')->assertSee('Détections relancées sur 2 compte(s).')->assertDontSee('Electra Energie')->assertDontSee('À confirmer');
        $this->assertSame(['rejected', false, false], [$this->recurrence('ELECTRA ENERGIE')->state->value, $this->recurrence('ELECTRA ENERGIE')->fixed_charge, $this->recurrence('ELECTRA ENERGIE')->subscription]);
        $page->set('view', 'rejected')->assertSee('Electra Energie')->assertSee('refusée')->set('view', '')->assertDontSee('Electra Energie');
        $page->call('stop', $this->recurrence('ELECTRA ENERGIE')->id)->assertNotFound();
    }

    public function test_a_recurring_expense_is_corrected_and_shows_its_payments_and_its_price(): void
    {
        $page = $this->charges($this->alice);
        $streamflix = $this->recurrence('STREAMFLIX');
        $page->call('confirm', $streamflix->id, 'subscription');

        // Its name, its frequency and what it is are corrected; an empty name or an unknown frequency is refused.
        $page->call('startEditing', $streamflix->id)->assertSet('form.name', 'Streamflix')->assertSet('form.frequency', 'monthly')->assertSet('form.kind', 'subscription')
            ->set('form.name', '   ')->call('amend')->assertHasErrors('form.name')
            ->set('form.name', 'Films et séries')->set('form.frequency', 'daily')->call('amend')->assertHasErrors('form.frequency')
            ->set('form', ['name' => ['x'], 'frequency' => 7])->call('amend')->assertHasErrors(['form.name', 'form.frequency']);
        $this->assertSame('Streamflix', $streamflix->refresh()->name);
        // Quarterly instead of monthly: 14,99 a quarter is 59,96 a year and 5,00 a month (4,9967).
        $page->set('form', ['name' => 'Films et séries', 'frequency' => 'quarterly', 'kind' => 'subscription'])->call('amend')->assertHasNoErrors()
            ->assertSee('« Films et séries » est corrigée.')
            ->assertSeeInOrder(['Films et séries', 'abonnement', 'trimestrielle', $this->euros('14,99'), $this->euros('5,00'), $this->euros('59,96')]);
        $this->assertSame(['Films et séries', 'quarterly', true, 'STREAMFLIX'], [$streamflix->refresh()->name, $streamflix->frequency->value, $streamflix->fixed_charge, $streamflix->label_key]);

        // Its payments, what it really took over twelve months — 4 × 13,49 + 14,99 — and the change of its price: 1,50 more, 11,1 %.
        $page->set('openId', $streamflix->id)
            ->assertSee('Films et séries — paiements et historique')
            ->assertSeeInOrder(['5 paiement(s) sur « Courant Alice »', $this->euros('68,95')])
            ->assertSeeInOrder(['Variations de montant', '05/06/2026', $this->euros('13,49'), $this->euros('14,99'), $this->euros('1,50'), "+11,1\u{00A0}%", 'à suivre : un seul paiement à ce montant'])
            ->assertSeeInOrder(['Derniers paiements', '05/06/2026', $this->euros('14,99'), '05/05/2026', $this->euros('13,49'), '05/02/2026'])
            ->assertSeeInOrder(['Décisions', 'confirmée, abonnement, par Alice Martin', 'modifiée : « Films et séries », trimestrielle, abonnement, par Alice Martin'])
            ->assertSeeHtml('/transactions?compte='.$this->checking->id.'&amp;libelle=STREAMFLIX');
        // The register lists these payments under that link, and no other line.
        $listed = Livewire::actingAs($this->alice)->withQueryParams(['compte' => $this->checking->id, 'libelle' => 'STREAMFLIX'])->test(Transactions::class)->viewData('lines');
        $this->assertSame([5, -6895], [$listed->count(), $listed->sum('amount_cents')]);

        // A charge that varies every time has no price to follow.
        $page->call('confirm', $this->recurrence('ELECTRA ENERGIE')->id, 'fixed')->set('openId', $this->recurrence('ELECTRA ENERGIE')->id)
            ->assertSee('Le montant varie d’un paiement à l’autre');
    }

    public function test_a_person_follows_by_hand_the_payments_of_a_line(): void
    {
        $shop = $this->paid['shop'][0];

        // From a line of the register: every payment of its label, past and to come.
        $page = $this->charges($this->alice, ['depuis' => $shop->id])
            ->assertSee('Suivre « CARTE HYPER DU CENTRE »')->assertSet('form.name', 'Hyper Du Centre')
            ->set('form.name', 'Courses du mois')->set('form.frequency', 'monthly')->set('form.kind', 'fixed')
            ->call('follow')->assertHasNoErrors()
            ->assertSee('« Courses du mois » est suivie : 8 paiement(s) de ce libellé lui sont rattachés.')
            ->assertSet('from', '');
        $followed = $this->recurrence('HYPER DU CENTRE');
        $this->assertSame(['confirmed', 'manual', null, true, false, 'Alice Martin'], [$followed->state->value, $followed->origin, $followed->amount_cents, $followed->fixed_charge, $followed->subscription, $followed->history[0]['name']]);
        // Its payments of May count as fixed charges from now on: 70,00.
        $this->assertSame([-7000, 1], [Analysis::totals(Period::month(2026, 5))['fixed_charges'], Analysis::totals(Period::month(2026, 5))['fixed_count']]);

        // Only the payments of about one amount, when the label serves for something else too.
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-05-08' => -699, '2026-05-17' => -4500, '2026-06-08' => -699]);
        $one = Transaction::query()->where('label_key', 'AMAZIN MARKET')->where('amount_cents', -699)->orderBy('booked_on')->firstOrFail();
        $this->charges($this->alice, ['depuis' => $one->id])->set('form.only_amount', true)->call('follow')->assertHasNoErrors()->assertSee('2 paiement(s)');
        $this->assertSame([-699, true], [$this->recurrence('AMAZIN MARKET')->amount_cents, $this->recurrence('AMAZIN MARKET')->subscription]);
        // Asked again for the same payments: the same recurring expense, corrected — never two.
        $this->charges($this->alice, ['depuis' => $one->id])->set('form.only_amount', true)->set('form.name', 'Livraison')->call('follow')->assertHasNoErrors();
        $this->assertSame(['Livraison', 1], [$this->recurrence('AMAZIN MARKET')->name, Recurrence::query()->where('label_key', 'AMAZIN MARKET')->count()]);
        // A payment is followed once: the whole label is refused beside the amount followed, and one amount beside a label followed whole.
        $purchase = Transaction::query()->where('label_key', 'AMAZIN MARKET')->where('amount_cents', -4500)->sole();
        $this->charges($this->alice, ['depuis' => $purchase->id])->call('follow')->assertHasErrors('recurrences')
            ->assertSee('Des paiements de ce libellé sont déjà suivis à part (« Livraison »)');
        $this->charges($this->alice, ['depuis' => $shop->id])->set('form.only_amount', true)->call('follow')->assertHasErrors('recurrences')
            ->assertSee('Tous les paiements de ce libellé sont déjà suivis par « Courses du mois ».');
        $this->assertSame(2, Recurrence::query()->whereIn('label_key', ['AMAZIN MARKET', 'HYPER DU CENTRE'])->count());

        // What is no expense is not offered, and cannot be forced: money received, a line of someone else, anything else.
        foreach ([$this->paid['salary'][0]->id, $this->paid['gym'][0]->id, 'not-an-identifier', '00000000-0000-4000-8000-000000000000'] as $from) {
            $this->charges($this->alice, ['depuis' => $from])->assertDontSee('Suivre «')->call('follow')->assertNotFound();
        }
        $this->assertSame(0, Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('label_key', 'EMPLOYEUR EXEMPLE')->count());
    }

    public function test_recurring_expenses_of_others_are_out_of_sight_and_out_of_reach(): void
    {
        $this->charges($this->alice);   // Alice's accounts are worked out
        [$private, $shared] = [$this->recurrence('STREAMFLIX'), $this->recurrence('BAILLEUR EXEMPLE')];

        // Bob: the joint account and his own. He decides on the joint account, and his name is kept.
        $bob = $this->charges($this->bob)->assertSee('À confirmer (2)')->assertSee('Bailleur Exemple')->assertSee('Salle Zen')
            ->assertDontSee('Streamflix')->assertDontSee('Electra')->assertDontSee('Courant Alice');
        foreach (['confirm' => [$private->id, 'fixed'], 'reject' => [$private->id], 'stop' => [$private->id], 'resume' => [$private->id], 'startEditing' => [$private->id]] as $action => $arguments) {
            $this->charges($this->bob)->call($action, ...$arguments)->assertNotFound();
        }
        $this->charges($this->bob)->set('editingId', $private->id)->set('form', ['name' => 'À moi', 'frequency' => 'monthly'])->call('amend')->assertNotFound();
        $this->charges($this->bob)->set('openId', $private->id)->assertDontSee('paiements et historique')->assertDontSee('Streamflix');
        $this->charges($this->bob, ['depuis' => $this->paid['streamflix'][0]->id])->assertDontSee('Suivre «')->call('follow')->assertNotFound();
        $this->assertSame(['proposed', 'Streamflix', []], [$private->refresh()->state->value, $private->name, $private->history]);
        $bob->call('confirm', $shared->id, 'fixed')->assertHasNoErrors();
        $this->assertSame(['confirmed', 'Bob Martin'], [$shared->refresh()->state->value, $shared->history[0]['name']]);
        // Alice reads who decided, and what Bob follows on his own account never reaches her.
        $this->charges($this->alice)->set('openId', $shared->id)->assertSee('confirmée, charge fixe, par Bob Martin')->assertDontSee('Salle Zen');

        // Someone of another household and an administrator: nothing to see, nothing to do — whatever identifier is sent.
        foreach ([$this->carol, User::factory()->admin()->create()] as $other) {
            $this->charges($other)->assertDontSee('À confirmer')->assertDontSee('Bailleur')->assertDontSee('Streamflix')->assertDontSee('Salle Zen')->assertSee('Rien à afficher ici');
            $this->charges($other, ['vue' => 'fixed', 'detail' => $shared->id, 'depuis' => $this->paid['rent'][0]->id])->assertDontSee('Bailleur')->assertDontSee('Suivre «');
            foreach ([[$shared->id, 'plain'], [$private->id, 'both']] as $arguments) {
                $this->charges($other)->call('confirm', ...$arguments)->assertNotFound();
            }
            $this->charges($other)->call('reject', $shared->id)->assertNotFound();
        }
        // What a browser never sends is answered like nothing.
        $this->charges($this->alice)->call('confirm', $private->id, 'whatever')->assertNotFound();
        $this->charges($this->alice)->call('confirm', 'abc', 'fixed')->assertNotFound();
        $this->charges($this->alice, ['vue' => "\xff", 'depuis' => "\xc3\x28", 'detail' => "\xff"])->assertOk()->assertSee('À confirmer');
        $this->assertSame('proposed', $private->refresh()->state->value);
        $this->app['auth']->forgetGuards();
        $this->get('/charges')->assertRedirect('/login');
        $this->get('/alertes')->assertRedirect('/login');
    }

    public function test_alerts_are_read_explained_and_answered(): void
    {
        // Three proposals and a payment unusually high: 160,00 where 150,00 was the most, and 70,00 the median.
        $page = $this->alertsPage($this->alice)
            ->assertSee('Les alertes à traiter (4)')
            ->assertSeeInOrder(['13/06/2026', 'Dépense inhabituelle', 'Courant Alice', '« CARTE HYPER DU CENTRE »', $this->euros('160,00').' le 13/06/2026 : plus que chacun des 7 paiements précédents de ce libellé (au plus '.$this->euros('150,00').') et au moins le double de leur médiane ('.$this->euros('70,00').')', 'à traiter'])
            ->assertSeeInOrder(['Nouvelle récurrence détectée', '« Electra Energie » revient à une fréquence mensuelle : 4 paiements de suite, le dernier de '.$this->euros('70,90').' le 12/06/2026. Montants variables.'])
            ->assertSeeInOrder(['Abonnement potentiel', 'Compte commun', '« Bailleur Exemple » revient à une fréquence mensuelle'])
            ->assertSee('Inhabituel ne veut pas dire anormal')
            ->assertDontSee('Salle Zen')->assertDontSee('fraude avérée'); // harness:absent-on-purpose an unusual payment is never worded as a proven fraud
        $unusual = Alert::query()->where('type', 'unusual_payment')->sole();
        // Each alert leads to the lines it is about.
        $page->assertSeeHtml('/transactions?compte='.$this->checking->id.'&amp;libelle=HYPER%20DU%20CENTRE&amp;du=2026-06-13&amp;au=2026-06-13');
        // Its answers stay at hand; the rarer actions are behind « Autres actions », named after the alert (REC-007).
        $page->assertSeeInOrder(['Inhabituelle, en effet</button>', 'Rien d\'inhabituel</button>', 'aria-label="Autres actions : Dépense inhabituelle du 13/06/2026"',
            'popover class="actions-pop"', 'Dépense exceptionnelle</button>', 'Vu</button>'], false);

        // The unusual payment is said to be an exceptional expense: the line is marked, the alert confirmed.
        $page->call('exceptional', $unusual->id)->assertHasNoErrors()->assertSee('Dépense marquée exceptionnelle')->assertSee('Les alertes à traiter (3)');
        $this->assertSame([true, 'confirmed', $this->alice->id], [$this->paid['shop'][7]->refresh()->exceptional, $unusual->refresh()->state->value, $unusual->decided_by]);
        // An answer is given once: answered, an alert takes no other answer, from her or from anybody, whatever is sent.
        $this->alertsPage($this->alice)->call('decide', $unusual->id, 'rejected')->assertNotFound();
        $this->alertsPage($this->alice)->call('exceptional', $unusual->id)->assertNotFound();
        $this->assertSame(['confirmed', $this->alice->id], [$unusual->refresh()->state->value, $unusual->decided_by]);
        // Refusing the alert of a proposal refuses the proposal; confirming one follows it for what it seems to be.
        $page->call('decide', Alert::query()->where('recurrence_id', $this->recurrence('ELECTRA ENERGIE')->id)->sole()->id, 'rejected')->assertSee('Alerte rejetée.');
        $page->call('decide', Alert::query()->where('recurrence_id', $this->recurrence('STREAMFLIX')->id)->sole()->id, 'confirmed')->assertSee('Alerte confirmée.');
        $this->assertSame(['rejected', 'confirmed', true, true], [$this->recurrence('ELECTRA ENERGIE')->state->value, $this->recurrence('STREAMFLIX')->state->value, $this->recurrence('STREAMFLIX')->subscription, $this->recurrence('STREAMFLIX')->fixed_charge]);
        // "Seen" answers the alert and leaves the proposal as it is.
        $page->call('decide', Alert::query()->where('recurrence_id', $this->recurrence('BAILLEUR EXEMPLE')->id)->sole()->id, 'handled')->assertSee('Aucune alerte à traiter.');
        $this->assertSame('proposed', $this->recurrence('BAILLEUR EXEMPLE')->state->value);

        // Now that the subscription is followed, its price is watched: 14,99 instead of 13,49 on the 5th of June.
        $page = $this->alertsPage($this->alice)
            ->assertSee('Les alertes à traiter (1)')
            ->assertSeeInOrder(['05/06/2026', 'Hausse de tarif potentielle', '« Streamflix » : '.$this->euros('14,99').' le 05/06/2026 au lieu de '.$this->euros('13,49').', soit '.$this->euros('1,50')." de plus (+11,1\u{00A0}%) ; en équivalent, ".$this->euros('1,50').' de plus par mois et '.$this->euros('18,00').' par an.', 'à vérifier']);
        $price = Alert::query()->where('type', 'price_increase')->sole();
        // Its one rarer action is no group: « Vu » stays on the row, without a menu (REC-007, S1).
        $page->assertSeeHtml('<button type="button" class="link" wire:click="decide(\''.$price->id.'\', \'handled\')">Vu</button>')
            ->assertDontSeeHtml('actions-alert-'.$price->id);
        $page->call('decide', $price->id, 'confirmed')->assertSee('Aucune alerte à traiter.');
        // Worked out again and again: nothing comes back, nothing doubles.
        Detector::refreshVisible(all: true);
        Detector::refreshVisible(all: true);
        $this->assertSame(['confirmed' => 3, 'handled' => 1, 'rejected' => 1], DB::table('alerts')->where('account_id', '!=', $this->bobChecking->id)->selectRaw('state, count(*) as n')->groupBy('state')->orderBy('state')->pluck('n', 'state')->all());

        // Every alert stays readable with what was made of it, and by whom.
        $this->alertsPage($this->alice, ['etat' => 'all'])
            ->assertSeeInOrder(['Dépense inhabituelle', 'confirmée', 'Alice Martin, 15/06/2026'])
            ->assertSee('rejetée')->assertSee('traitée')
            ->assertDontSee('C\'est une hausse', false);
        // An alert about a line that was removed goes out of sight with it.
        $this->paid['shop'][7]->refresh()->delete();
        $this->alertsPage($this->alice, ['etat' => 'all'])->assertDontSee('Dépense inhabituelle');
        // The header tells how many wait, on every page.
        Alert::query()->where('type', 'price_increase')->sole()->decide(AlertState::Open);
        $this->actingAs($this->alice)->get('/comptes')->assertOk()->assertSee('aria-label="Alertes : 1 à traiter"', false);
        $this->actingAs($this->carol)->get('/comptes')->assertOk()->assertSee('aria-label="Alertes : aucune à traiter"', false)->assertDontSee('Alertes : 1 à traiter');
    }

    public function test_alerts_of_others_are_out_of_sight_and_out_of_reach(): void
    {
        $this->alertsPage($this->alice);
        $private = Alert::query()->where('type', 'unusual_payment')->sole();
        $shared = Alert::query()->where('account_id', $this->joint->id)->sole();

        // Bob reads the alert of the joint account and those of his own account, and answers them.
        $bob = $this->alertsPage($this->bob)->assertSee('Les alertes à traiter (2)')->assertSee('Bailleur Exemple')->assertSee('Salle Zen')
            ->assertDontSee('Streamflix')->assertDontSee('HYPER')->assertDontSee('Electra')->assertDontSee('Courant Alice');
        // The bell of every page counts those two and none of the alerts of Alice's own account.
        $this->actingAs($this->bob)->get('/exports')->assertOk()->assertSee('aria-label="Alertes : 2 à traiter"', false);
        foreach ([['decide', [$private->id, 'confirmed']], ['decide', [$private->id, 'handled']], ['exceptional', [$private->id]]] as [$action, $arguments]) {
            $this->alertsPage($this->bob)->call($action, ...$arguments)->assertNotFound();
        }
        $this->assertSame(['open', false], [$private->refresh()->state->value, $this->paid['shop'][7]->refresh()->exceptional]);
        $bob->call('decide', $shared->id, 'handled')->assertHasNoErrors();
        $this->assertSame(['handled', $this->bob->id], [$shared->refresh()->state->value, $shared->decided_by]);
        $this->alertsPage($this->alice, ['etat' => 'all'])->assertSeeInOrder(['Bailleur Exemple', 'traitée', 'Bob Martin']);

        foreach ([$this->carol, User::factory()->admin()->create()] as $other) {
            $this->alertsPage($other, ['etat' => 'all'])->assertSee('Aucune alerte.')->assertDontSee('Bailleur')->assertDontSee('HYPER')->assertDontSee('Salle Zen');
            // Nor does their bell count any of the alerts that still wait on the accounts of the others.
            $this->actingAs($other)->get('/exports')->assertOk()->assertSee('aria-label="Alertes : aucune à traiter"', false)->assertDontSee('<span class="dot"', false);
            $this->alertsPage($other)->call('decide', $shared->id, 'rejected')->assertNotFound();
            $this->alertsPage($other)->call('exceptional', $private->id)->assertNotFound();
        }
        // What a browser never sends: an answer that is none, an alert that is none, an alert of another kind.
        $this->alertsPage($this->alice)->call('decide', $private->id, 'open')->assertNotFound();
        $this->alertsPage($this->alice)->call('decide', $private->id, 'whatever')->assertNotFound();
        $this->alertsPage($this->alice)->call('decide', 'abc', 'handled')->assertNotFound();
        $this->alertsPage($this->alice)->call('exceptional', Alert::query()->where('account_id', $this->checking->id)->where('type', 'subscription')->sole()->id)->assertNotFound();
        $this->alertsPage($this->alice, ['etat' => "\xff"])->assertOk();
        $this->assertSame('open', $private->refresh()->state->value);
    }

    public function test_only_what_is_still_an_expense_is_said_exceptional_from_its_alert(): void
    {
        $this->alertsPage($this->alice);
        $unusual = Alert::query()->where('type', 'unusual_payment')->sole();
        // Since the alert was raised, a person classified the line as income: it is an expense no longer.
        $this->paid['shop'][7]->refresh()->categorise(Category::query()->where('code', 'work.salary')->sole());

        $this->alertsPage($this->alice)->call('exceptional', $unusual->id)->assertHasErrors('alerts')->assertSee('Seule une dépense se marque comme exceptionnelle');
        $this->assertSame([false, 'open'], [$this->paid['shop'][7]->refresh()->exceptional, $unusual->refresh()->state->value]);
    }

    public function test_the_filters_of_the_register_made_for_these_pages_list_nothing_of_others(): void
    {
        Livewire::actingAs($this->alice)->test(Transactions::class)->call('markExceptional', $this->paid['shop'][7]->id, true)->assertHasNoErrors();
        $lines = fn (User $user, array $query) => Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class)->viewData('lines');

        // Alice: the five payments of a label — 4 × 13,49 + 14,99 —, and the expense she said exceptional.
        $this->assertSame([5, -6895], [$lines($this->alice, ['libelle' => 'STREAMFLIX'])->count(), $lines($this->alice, ['libelle' => 'STREAMFLIX'])->sum('amount_cents')]);
        $this->assertSame([$this->paid['shop'][7]->id], $lines($this->alice, ['exceptionnelle' => '1'])->pluck('id')->all());
        // A filter that no field shows is said on the page, and taken off there.
        Livewire::actingAs($this->alice)->withQueryParams(['libelle' => 'STREAMFLIX'])->test(Transactions::class)
            ->assertSee('Seules les opérations du libellé « STREAMFLIX » sont listées.')
            ->set('label', '')->assertDontSee('Seules les opérations du libellé');

        // Another member of the household, someone of another household, an administrator: nothing, whatever account is named.
        foreach ([$this->bob, $this->carol, User::factory()->admin()->create()] as $other) {
            foreach ([['libelle' => 'STREAMFLIX'], ['libelle' => 'STREAMFLIX', 'compte' => $this->checking->id], ['exceptionnelle' => '1'], ['exceptionnelle' => '1', 'compte' => $this->checking->id], ['libelle' => 'HYPER DU CENTRE', 'exceptionnelle' => '1']] as $query) {
                $this->assertCount(0, $lines($other, $query));
            }
        }
        // Each reads the labels of their own accounts: the gym is Bob's.
        $this->assertSame([3, 0], [$lines($this->bob, ['libelle' => 'SALLE ZEN'])->count(), $lines($this->alice, ['libelle' => 'SALLE ZEN'])->count()]);
    }

    public function test_an_amount_at_the_limit_of_what_is_entered_breaks_none_of_these_pages(): void
    {
        $limit = -99999999999999999;   // 999 999 999 999 999,99 paid
        // Every week at the limit; and one such payment under a label that also takes 6,99 every month.
        $this->pay($this->checking, 'PRLV SEPA GEANT', ['2026-05-18' => $limit, '2026-05-25' => $limit, '2026-06-01' => $limit, '2026-06-08' => $limit]);
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-04-08' => -699, '2026-05-08' => -699, '2026-06-08' => -699, '2026-06-09' => $limit]);

        $page = $this->charges($this->alice)->assertOk()->assertSee('À confirmer (5)')->assertSeeInOrder(['Amazin Market', 'paiements de '.$this->euros('6,99')])->assertSee('Geant');
        $page->call('confirm', $this->recurrence('GEANT')->id, 'both')->assertHasNoErrors()
            ->call('confirm', $this->recurrence('AMAZIN MARKET')->id, 'subscription')->assertHasNoErrors()
            // 52 payments a year: 51 999 999 999 999 999,48, and a twelfth of it a month.
            ->assertSeeInOrder(['Geant', 'hebdomadaire', $this->euros('999 999 999 999 999,99'), $this->euros('4 333 333 333 333 333,29'), $this->euros('51 999 999 999 999 999,48')])
            ->set('openId', $this->recurrence('AMAZIN MARKET')->id)->assertSee('3 paiement(s) sur « Courant Alice »');
        $this->assertSame([-699, 3], [$this->recurrence('AMAZIN MARKET')->amount_cents, $this->recurrence('AMAZIN MARKET')->payments()->count()]);
        $this->alertsPage($this->alice, ['etat' => 'all'])->assertOk();
        Livewire::actingAs($this->alice)->withQueryParams([])->test(Dashboard::class)->assertOk()->assertSee('Abonnements payés sur la période');
        foreach (['/', '/charges', '/alertes', '/transactions?fixe=1', '/analyses'] as $address) {
            $this->actingAs($this->alice)->get($address)->assertOk();
        }
    }

    public function test_exceptional_expenses_are_marked_by_hand_and_stay_in_every_total(): void
    {
        $register = Livewire::actingAs($this->alice)->test(Transactions::class);
        [$big, $small] = [$this->paid['shop'][7], $this->paid['shop'][6]];
        $june = fn () => Analysis::totals(Period::month(2026, 6));
        $spent = $june()['expense'];   // 14,99 + 70,90 + 160,00 + 780,00 = 1 025,89
        $this->assertSame(-102589, $spent);

        // One line, then several at once; each change keeps its author.
        $register->call('markExceptional', $big->id, true)->assertHasNoErrors()->assertSee('1 opération(s) marquée(s) dépense exceptionnelle.')->assertSeeHtml('<span class="badge">Exceptionnelle</span>');
        $register->set('selected', [$small->id, $this->paid['salary'][0]->id, $this->paid['rent'][3]->id])->call('markSelectedExceptional', true)
            ->assertSee('2 opération(s) marquée(s) dépense exceptionnelle. 1 laissée(s) : ce ne sont pas des dépenses.');
        $this->assertSame([true, true, true, false], [$big->refresh()->exceptional, $small->refresh()->exceptional, $this->paid['rent'][3]->refresh()->exceptional, $this->paid['salary'][0]->refresh()->exceptional]);
        $this->assertSame([[false, $this->alice->id], [true, $this->alice->id]], DB::table('transaction_versions')->where('transaction_id', $big->id)->orderBy('id')->get()->map(fn (object $version) => [$version->exceptional, $version->user_id])->all());
        // Still spent: the total does not move; the exceptional ones are counted apart. June: 160,00 + 780,00.
        $this->assertSame([$spent, -94000, 2], [$june()['expense'], $june()['exceptional'], $june()['exceptional_count']]);
        // Nothing was received in June: the balance of flows is what was spent, exceptional or not.
        $this->assertSame([0, -102589], [$june()['income'], $june()['flow_balance']]);

        // The register lists them, and only them.
        $listed = Livewire::actingAs($this->alice)->withQueryParams(['exceptionnelle' => '1', 'du' => '2026-06-01', 'au' => '2026-06-30'])->test(Transactions::class)->viewData('lines');
        $this->assertSame([2, -94000], [$listed->count(), $listed->sum('amount_cents')]);
        // Money received is no expense, hence no exceptional expense; an adjustment takes no mark.
        $register->call('markExceptional', $this->paid['salary'][0]->id, true)->assertHasErrors('register');
        $adjustment = new Transaction(['amount_cents' => -500, 'booked_on' => '2026-06-10', 'label' => 'Ajustement de test']);
        $adjustment->account_id = $this->checking->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $register->call('markExceptional', $adjustment->id, true)->assertHasErrors('register');
        // Taken back, one by one or together; taking back what is not marked is said.
        $register->call('markExceptional', $big->id, false)->assertSee('1 opération(s) ne sont plus des dépenses exceptionnelles.');
        $register->set('selected', [$small->id, $this->paid['rent'][3]->id])->call('markSelectedExceptional', false)->assertHasNoErrors();
        $register->call('markExceptional', $big->id, false)->assertHasErrors('register');
        $this->assertSame([0, 0], [$june()['exceptional'], $june()['exceptional_count']]);

        // Nobody marks what they do not see.
        Livewire::actingAs($this->bob)->test(Transactions::class)->call('markExceptional', $big->id, true)->assertNotFound();
        Livewire::actingAs($this->bob)->test(Transactions::class)->set('selected', [$big->id])->call('markSelectedExceptional', true)->assertHasErrors('register');
        $this->assertFalse($big->refresh()->exceptional);
        // Each expense of the register offers, in its detail, to be followed as a recurring one; money received does not.
        $register = Livewire::actingAs($this->alice)->withQueryParams([])->test(Transactions::class)->assertDontSeeHtml('/charges?depuis=');
        $register->call('toggleDetail', $big->id)->assertSee('Libellé en entier')->assertSeeHtml('/charges?depuis='.$big->id);
        $register->call('toggleDetail', $this->paid['salary'][0]->id)->assertSee('Libellé en entier')->assertDontSeeHtml('/charges?depuis=');
    }

    public function test_the_dashboard_sums_up_fixed_charges_subscriptions_alerts_and_exceptional_expenses(): void
    {
        $dashboard = fn (User $user, string $period = 'last-month') => Livewire::actingAs($user)->withQueryParams(['periode' => $period])->test(Dashboard::class);

        // May, before anything is decided: nothing is a fixed charge yet, and the page says what waits.
        $dashboard($this->alice)
            ->assertSeeInOrder(['Reste à vivre après charges fixes', 'incomplet', 'Aucune charge fixe payée sur la période', '3 dépense(s) récurrente(s) détectée(s)', 'attendent votre décision'])
            ->assertSeeHtml('<span class="count hot">3</span>Dépenses récurrentes proposées</a>')
            // What waits is read on every account she sees, like the page of the alerts it leads to.
            ->assertSeeInOrder(['<h2>À traiter</h2>', '<span class="count hot">4</span>Alertes ouvertes', 'Abonnements payés sur la période', $this->euros('0,00'), 'Dépenses exceptionnelles', $this->euros('0,00')], false)
            ->assertDontSee('sur les comptes cochés');
        // Beside the reste à vivre, the proposals of the accounts ticked — Streamflix and Electra on her account, the rent on
        // the joint one —; under « À traiter », all three, whatever the accounts ticked, as on the page they lead to.
        foreach ([[$this->checking, 2], [$this->joint, 1]] as [$ticked, $proposed]) {
            $dashboard($this->alice)->call('toggleAccount', $ticked->id)
                ->assertSeeInOrder(['Reste à vivre après charges fixes', $proposed.' dépense(s) récurrente(s) détectée(s)', 'sur les comptes cochés attendent votre décision'])
                ->assertSeeHtml('<span class="count hot">3</span>Dépenses récurrentes proposées</a>')
                ->assertSee('quels que soient les comptes cochés : ceux-ci ne valent que pour les montants');
        }

        // She confirms the rent as a fixed charge and the subscription, and says one purchase of May was exceptional.
        $this->charges($this->alice, [])->call('confirm', $this->recurrence('BAILLEUR EXEMPLE')->id, 'fixed')->call('confirm', $this->recurrence('STREAMFLIX')->id, 'subscription')->assertHasNoErrors();
        Livewire::actingAs($this->alice)->test(Transactions::class)->call('markExceptional', $this->paid['shop'][6]->id, true)->assertHasNoErrors();
        // May: 2 500,00 received; the rent of 780,00 is the fixed charge paid; 13,49 of subscription; 70,00 exceptional.
        $dashboard($this->alice)
            ->assertSeeInOrder(['Reste à vivre après charges fixes', $this->euros('1 706,51'), '2 charge(s) fixe(s) payée(s)', $this->euros('793,49'), 's\'il en manque, ce reste est surestimé', '1 dépense(s) récurrente(s) détectée(s)'], false)
            ->assertSeeHtml('<span class="count hot">1</span>Dépenses récurrentes proposées</a>')
            ->assertSeeInOrder(['Abonnements payés sur la période', $this->euros('13,49'), '1 paiement(s)', $this->euros('14,99').' par mois en équivalent', 'une estimation, pas un paiement'])
            ->assertSeeInOrder(['Dépenses exceptionnelles', $this->euros('70,00'), '1 opération(s)', 'comptées dans les dépenses effectuées'])
            // Two proposals are answered; one waits, with the unusual payment and the new price of the subscription now followed.
            ->assertSeeInOrder(['<h2>À traiter</h2>', '<span class="count hot">3</span>Alertes ouvertes', 'Dépenses sur douze mois'], false)
            ->assertSeeHtml('<a href="'.route('alerts').'"><span class="count hot">3</span>Alertes ouvertes</a>')
            // The three indicators stay three figures: 2 500,00 - 13,49 - 55,10 - 70,00 - 780,00 of flows.
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 581,41'), 'Reste à vivre après charges fixes', $this->euros('1 706,51'), 'Liquidités disponibles'])
            ->assertSeeHtml('/transactions?du=2026-05-01&amp;au=2026-05-31&amp;exceptionnelle=1')
            ->assertSeeHtml('/charges?vue=subscriptions');
        // On her private account alone: no rent, but the subscription is a fixed charge. On the joint account alone: the rent, and nothing else.
        $dashboard($this->alice)->call('toggleAccount', $this->checking->id)
            ->assertSeeInOrder(['Reste à vivre après charges fixes', $this->euros('2 486,51'), '1 charge(s) fixe(s) payée(s)'])
            ->assertSeeInOrder(['<h2>À traiter</h2>', '<span class="count hot">3</span>Alertes ouvertes', 'quels que soient les comptes cochés', 'Abonnements payés sur la période', $this->euros('13,49')], false);
        $dashboard($this->alice)->call('toggleAccount', $this->joint->id)
            ->assertSeeInOrder(['Reste à vivre après charges fixes', '-'.$this->euros('780,00'), '1 charge(s) fixe(s) payée(s)'])
            // The alerts of her private account still wait, whatever the accounts ticked: the page they lead to shows them.
            ->assertSeeInOrder(['<h2>À traiter</h2>', '<span class="count hot">3</span>Alertes ouvertes', 'quels que soient les comptes cochés', 'Abonnements payés sur la période', $this->euros('0,00'), 'Dépenses exceptionnelles', $this->euros('0,00')], false)
            ->assertDontSee('13,49');

        // Bob: the rent Alice confirmed on the joint account, his own proposal, and nothing of her private account.
        $dashboard($this->bob)
            ->assertSeeInOrder(['Reste à vivre après charges fixes', '-'.$this->euros('780,00'), '1 charge(s) fixe(s) payée(s)', '1 dépense(s) récurrente(s) détectée(s)'])
            ->assertSeeHtml('<span class="count hot">1</span>Dépenses récurrentes proposées</a>')
            ->assertSeeInOrder(['<h2>À traiter</h2>', '<span class="count hot">1</span>Alertes ouvertes', 'Abonnements payés sur la période', $this->euros('0,00'), 'Dépenses exceptionnelles', $this->euros('0,00')], false)
            ->assertDontSee('13,49')->assertDontSee('Courant Alice');
        foreach ([$this->carol, User::factory()->admin()->create()] as $other) {
            $dashboard($other)->assertDontSee('Alertes ouvertes')->assertDontSee('€');
        }
    }
}
