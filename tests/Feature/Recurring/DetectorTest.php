<?php

namespace Tests\Feature\Recurring;

use App\Enums\AccountType;
use App\Enums\AlertState;
use App\Enums\Frequency;
use App\Enums\RecurrenceState;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Alerts;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Category;
use App\Models\Household;
use App\Models\Recurrence;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use App\Recurring\Overview;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Recurring expenses proposed and alerts raised from the register (docs/FINANCE.md R-22, R-24, R-26,
 * R-27; INV-18): what is found, what is not, what a person decided and stays decided, no alert
 * twice, and nothing of a private account anywhere else. Synthetic data, read on 15 June 2026;
 * expected figures are worked out by hand from the payments written in each test.
 */
class DetectorTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $checking;

    private Account $savings;

    private Account $joint;

    private Account $bobChecking;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = CarbonImmutable::parse('2026-06-15');
        $this->travelTo($this->today->setTime(12, 0));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2025-01-31')->create(['name' => 'Courant Alice']);
        $this->savings = Account::factory()->ownedBy($this->alice)->opening(0, '2025-01-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2025-01-31')->create(['name' => 'Compte commun']);
        $this->bobChecking = Account::factory()->ownedBy($this->bob)->opening(0, '2025-01-31')->create(['name' => 'Courant Bob']);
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

    private function detect(?Account $account = null): void
    {
        Detector::refresh($account ?? $this->checking, $this->today);
    }

    /**
     * @return list<array<int, mixed>> name, frequency, state, amount that tells it apart, proposed as a subscription — of every recurring expense of an account
     */
    private function recurrences(?Account $account = null): array
    {
        return Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', ($account ?? $this->checking)->id)->orderBy('label_key')->orderBy('amount_cents')->get()
            ->map(fn (Recurrence $each) => [$each->name, $each->frequency->value, $each->state->value, $each->amount_cents, $each->subscription])->all();
    }

    /**
     * @return list<array<int, mixed>> type, state, day, amount — of every alert of an account, oldest fact first
     */
    private function alerts(?Account $account = null): array
    {
        return DB::table('alerts')->where('account_id', ($account ?? $this->checking)->id)->orderBy('occurred_on')->orderBy('type')->orderBy('amount_cents')->get()
            ->map(fn (object $alert) => [$alert->type, $alert->state, $alert->occurred_on, $alert->amount_cents])->all();
    }

    /**
     * The figures an alert keeps, in the order of their names: the database gives them back in an order of its own.
     *
     * @return array<string, mixed>
     */
    private function details(Alert $alert): array
    {
        $details = $alert->details;
        ksort($details);

        return $details;
    }

    private function category(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    public function test_a_monthly_payment_of_one_price_is_proposed_once_as_a_subscription(): void
    {
        // The 5th of each month; April's is taken on Monday the 6th.
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX 20260305', ['2026-03-05' => -1349]);
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX 20260406', ['2026-04-06' => -1349]);
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX 20260505', ['2026-05-05' => -1349]);
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX 20260605', ['2026-06-05' => -1349]);
        $this->assertTrue(DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null);

        $this->detect();

        $this->assertSame([['Streamflix', 'monthly', 'proposed', null, true]], $this->recurrences());
        $this->assertSame([['subscription', 'open', '2026-06-05', -1349]], $this->alerts());
        $alert = Alert::query()->sole();
        $this->assertSame(['frequency' => 'monthly', 'name' => 'Streamflix', 'payments' => 4, 'steady' => true], $this->details($alert));
        $this->assertSame(Recurrence::query()->sole()->id, $alert->recurrence_id);
        $this->assertFalse(DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null);

        // Worked out again, as often as one likes, and after the same statement comes again: one of each.
        $this->detect();
        $this->detect();
        $this->assertCount(1, $this->recurrences());
        $this->assertCount(1, $this->alerts());
        // A proposal is nothing yet: no fixed charge, no line written, nothing forecast.
        $this->assertSame(4, DB::table('transactions')->count());
        $this->assertSame([false, null], [Recurrence::query()->sole()->fixed_charge, Transaction::query()->first()->fixed_charge]);
    }

    public function test_what_is_found_and_what_is_not(): void
    {
        // A charge that comes every month for another amount each time: recurring, not a subscription.
        $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-03-12' => -6137, '2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -7090]);
        // Shopping every Saturday, for another amount each time: recurring, weekly, not a subscription.
        $this->pay($this->checking, 'CARTE MARCHE DU SAMEDI', ['2026-05-23' => -3210, '2026-05-30' => -2875, '2026-06-06' => -4130, '2026-06-13' => -3655]);
        // Shopping every two or three days: no frequency.
        $this->pay($this->checking, 'CARTE EPICERIE DU COIN', ['2026-06-02' => -1250, '2026-06-04' => -830, '2026-06-07' => -2210, '2026-06-09' => -640, '2026-06-12' => -1575]);
        // Two monthly payments only: too few to say anything.
        $this->pay($this->checking, 'PRLV SEPA NOUVEAU SERVICE', ['2026-05-10' => -999, '2026-06-10' => -999]);
        // A yearly payment seen twice, of about the same amount (3,3 % more): worth asking.
        $this->pay($this->checking, 'PRLV SEPA ASSURANCE HABITAT', ['2025-06-02' => -18000, '2026-06-02' => -18600]);
        // Two payments a year apart of quite different amounts: nothing.
        $this->pay($this->checking, 'CARTE VOYAGES LOINTAINS', ['2025-06-08' => -45000, '2026-06-08' => -82000]);
        // Monthly once, but its last payment is more than two periods old: no longer running.
        $this->pay($this->checking, 'PRLV SEPA SALLE DE GYM', ['2025-12-03' => -2990, '2026-01-03' => -2990, '2026-02-03' => -2990, '2026-03-03' => -2990]);
        // Quarterly and half-yearly.
        $this->pay($this->checking, 'PRLV SEPA EAUX DE LA VILLE', ['2025-12-15' => -9210, '2026-03-16' => -6740, '2026-06-15' => -11530]);
        $this->pay($this->checking, 'PRLV SEPA TAXE ORDURES', ['2025-06-10' => -11000, '2025-12-10' => -11000, '2026-06-10' => -11000]);
        // Money coming in every month is no recurring expense.
        $this->pay($this->checking, 'VIR SEPA SALAIRE EXEMPLE', ['2026-03-28' => 250000, '2026-04-28' => 250000, '2026-05-28' => 250000]);

        $this->detect();

        $this->assertSame([
            ['Assurance Habitat', 'yearly', 'proposed', null, true],
            ['Eaux De La Ville', 'quarterly', 'proposed', null, false],
            ['Electra Energie', 'monthly', 'proposed', null, false],
            ['Marche Du Samedi', 'weekly', 'proposed', null, false],
            ['Taxe Ordures', 'half_yearly', 'proposed', null, true],
        ], $this->recurrences());
        // Each with its alert, named for what it seems to be; nothing else is raised.
        $this->assertSame([
            ['subscription', 'open', '2026-06-02', -18600],
            ['subscription', 'open', '2026-06-10', -11000],
            ['recurrence', 'open', '2026-06-12', -7090],
            ['recurrence', 'open', '2026-06-13', -3655],
            ['recurrence', 'open', '2026-06-15', -11530],
        ], $this->alerts());
    }

    public function test_one_label_that_carries_several_things_is_told_apart_by_amounts(): void
    {
        // A shop where one buys now and then, and which also takes 6,99 every month and 49,00 every quarter.
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-02-03' => -2350, '2026-03-21' => -8990, '2026-04-02' => -1299, '2026-05-17' => -4500, '2026-06-11' => -3120]);
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-03-08' => -699, '2026-04-08' => -699, '2026-05-08' => -699, '2026-06-08' => -699]);
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2025-12-01' => -4900, '2026-03-02' => -4900, '2026-06-01' => -4900]);

        $this->detect();

        $this->assertSame([
            ['Amazin Market', 'quarterly', 'proposed', -4900, true],
            ['Amazin Market', 'monthly', 'proposed', -699, true],
        ], $this->recurrences());
        // Each holds the payments of its amount, to the cent, and none of the purchases.
        [$quarterly, $monthly] = Recurrence::query()->orderBy('amount_cents')->get()->all();
        $this->assertSame([-4900, -4900, -4900], $quarterly->payments()->pluck('amount_cents')->all());
        $this->assertSame(['2026-03-08', '2026-04-08', '2026-05-08', '2026-06-08'], $monthly->payments()->get()->map(fn (Transaction $line) => $line->booked_on->toDateString())->all());
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-06-14' => -720, '2026-06-15' => -700]);   // other amounts: something else
        $this->assertSame([4, 3], [$monthly->payments()->count(), $quarterly->payments()->count()]);

        // Once one of them is decided, the other payments of the label are still read amount by amount.
        $monthly->confirm(fixedCharge: false, subscription: true);
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-03-20' => -1500, '2026-04-20' => -1500, '2026-05-20' => -1500]);
        $this->detect();
        $this->assertSame([
            ['Amazin Market', 'quarterly', 'proposed', -4900, true],
            ['Amazin Market', 'monthly', 'proposed', -1500, true],
            ['Amazin Market', 'monthly', 'confirmed', -699, true],
        ], $this->recurrences());
    }

    public function test_a_decision_made_by_a_person_is_never_undone(): void
    {
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-03-12' => -6137, '2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -7090]);
        $this->pay($this->checking, 'CARTE MARCHE DU SAMEDI', ['2026-05-23' => -3210, '2026-05-30' => -2875, '2026-06-06' => -4130, '2026-06-13' => -3655]);
        $this->detect();
        [$electra, $market, $streamflix] = Recurrence::query()->orderBy('label_key')->get()->all();

        $streamflix->confirm(fixedCharge: false, subscription: true);
        $electra->confirm(fixedCharge: true, subscription: false);
        $market->reject();
        $this->assertSame(['confirmée, abonnement', 'Alice Martin', $this->alice->id], [$streamflix->history[0]['action'], $streamflix->history[0]['name'], $streamflix->history[0]['by']]);
        $this->assertSame(['confirmée, charge fixe', 'refusée'], [$electra->history[0]['action'], $market->history[0]['action']]);

        // More payments, another run: what was decided stays, and what was refused is not proposed again.
        $this->pay($this->checking, 'CARTE MARCHE DU SAMEDI', ['2026-06-14' => -1990]);
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-06-14' => -1349]);
        $this->detect();
        $this->assertSame([
            ['Electra Energie', 'monthly', 'confirmed', null, false],
            ['Marche Du Samedi', 'weekly', 'rejected', null, false],
            ['Streamflix', 'monthly', 'confirmed', null, true],
        ], $this->recurrences());

        // No longer followed from the 10th of June: what was paid until then is still its payments, the rest is not.
        $streamflix->stop(CarbonImmutable::parse('2026-06-10'));
        $this->assertSame(['2026-03-05', '2026-04-06', '2026-05-05', '2026-06-05'], $streamflix->payments()->get()->map(fn (Transaction $line) => $line->booked_on->toDateString())->all());
        $this->detect();
        $this->assertSame(['Streamflix', 'monthly', 'stopped', null, true], $this->recurrences()[2]);
        $this->assertSame('ended', $streamflix->standing('2026-06-05', $this->today));
        // Followed again: every payment of the label is its payment again.
        $streamflix->resume();
        $this->assertSame(5, $streamflix->payments()->count());
        $this->assertSame(['confirmée, abonnement', 'suivi arrêté', 'suivi repris'], array_column($streamflix->refresh()->history, 'action'));

        // Its name, its frequency and what it is are corrected by hand; its account, label and amount are not.
        $electra->amend('Électricité', Frequency::Quarterly, fixedCharge: true, subscription: true);
        $this->detect();
        $this->assertSame(['Électricité', 'quarterly', 'confirmed', null, true], $this->recurrences()[0]);
        $this->assertSame('modifiée : « Électricité », trimestrielle, charge fixe et abonnement', $electra->history[1]['action']);
        $this->expectExceptionMessage('garde son compte');
        $electra->forceFill(['label_key' => 'AUTRE'])->save();
    }

    public function test_a_payment_that_seems_missing_makes_it_uncertain_never_ended(): void
    {
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349]);
        $this->detect();
        $streamflix = Recurrence::query()->sole();
        $streamflix->confirm(fixedCharge: false, subscription: true);

        // Paid on the 5th of May: until the 9th of June, 35 days later, nothing is late.
        $this->assertSame('active', $streamflix->standing('2026-05-05', CarbonImmutable::parse('2026-06-09')));
        $this->assertSame('uncertain', $streamflix->standing('2026-05-05', CarbonImmutable::parse('2026-06-10')));
        $this->assertSame('uncertain', $streamflix->standing(null, $this->today));
        // Months later it is still followed, and still only uncertain: nobody said it had stopped.
        $this->travelTo('2026-12-01 12:00');
        Detector::refresh($this->checking, CarbonImmutable::parse('2026-12-01'));
        $this->assertSame(RecurrenceState::Confirmed, $streamflix->refresh()->state);
        $this->assertSame('uncertain', $streamflix->standing('2026-05-05', CarbonImmutable::parse('2026-12-01')));
    }

    public function test_a_proposal_follows_the_register_and_goes_when_its_payments_go(): void
    {
        $lines = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->detect();
        $this->assertCount(1, $this->recurrences());

        // One payment removed: two are too few, the proposal and its alert go.
        $lines[0]->delete();
        $this->assertTrue(DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null);
        $this->detect();
        $this->assertSame([[], []], [$this->recurrences(), $this->alerts()]);
        // Restored: proposed again.
        $lines[0]->restore();
        $this->detect();
        $this->assertSame([['Streamflix', 'monthly', 'proposed', null, true]], $this->recurrences());
        $this->assertSame([['subscription', 'open', '2026-06-05', -1349]], $this->alerts());

        // Every payment gone — an import cancelled, say: nothing is left of the proposal.
        Transaction::removeMany(array_map(fn (Transaction $line) => $line->id, $lines));
        $this->detect();
        $this->assertSame([[], []], [$this->recurrences(), $this->alerts()]);
        // What a person decided stays, even without a payment left.
        foreach ($lines as $line) {
            $line->refresh()->restore();
        }
        $this->detect();
        Recurrence::query()->sole()->confirm(fixedCharge: true, subscription: true);
        Transaction::removeMany(array_map(fn (Transaction $line) => $line->id, $lines));
        $this->detect();
        $this->assertSame([['Streamflix', 'monthly', 'confirmed', null, true]], $this->recurrences());
    }

    public function test_transfers_adjustments_and_funds_going_out_are_no_recurring_expense(): void
    {
        // Savings every month, as a transfer between her accounts.
        foreach (['2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01'] as $day) {
            Transfer::between($this->checking, $this->savings, 20000, CarbonImmutable::parse($day), 'Epargne du mois');
        }
        // Money sent every month to an account that is not tracked, declared as a transfer.
        foreach ($this->pay($this->checking, 'VIR SEPA VERS COMPTE AILLEURS', ['2026-03-10' => -15000, '2026-04-10' => -15000, '2026-05-11' => -15000, '2026-06-10' => -15000]) as $line) {
            Transfer::ofSingleLeg($line, confirmed: true);
        }
        // An adjustment each month.
        foreach (['2026-03-31', '2026-04-30', '2026-05-31'] as $day) {
            $adjustment = new Transaction(['amount_cents' => -250, 'booked_on' => $day, 'label' => 'Ajustement de test']);
            $adjustment->account_id = $this->checking->id;
            $adjustment->kind = TransactionKind::Adjustment;
            $adjustment->save();
        }

        $this->detect();
        $this->detect($this->savings);

        $this->assertSame([[], [], [], []], [$this->recurrences(), $this->alerts(), $this->recurrences($this->savings), $this->alerts($this->savings)]);
    }

    public function test_a_line_that_becomes_a_transfer_or_stops_being_one_is_worked_out_again(): void
    {
        $due = fn (): bool => DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null;
        $lines = $this->pay($this->checking, 'VIR SEPA LOYER GARAGE', ['2026-04-10' => -6000, '2026-05-11' => -6000, '2026-06-10' => -6000]);
        $this->detect();
        $this->assertSame([[['Loyer Garage', 'monthly', 'proposed', null, true]], false], [$this->recurrences(), $due()]);

        // A suspected transfer leaves the line an expense; once confirmed, two payments are left: too few.
        $transfer = Transfer::ofSingleLeg($lines[0], confirmed: false);
        $this->detect();
        $this->assertCount(1, $this->recurrences());
        $transfer->confirm();
        $this->assertTrue($due());
        $this->detect();
        $this->assertSame([[], [], false], [$this->recurrences(), $this->alerts(), $due()]);

        // The transfer undone: the line is an expense again, and the proposal comes back.
        $transfer->dissolve();
        $this->assertTrue($due());
        $this->detect();
        $this->assertSame([['Loyer Garage', 'monthly', 'proposed', null, true]], $this->recurrences());

        // Declared at once as a transfer: the same.
        Transfer::ofSingleLeg($lines[1]->refresh(), confirmed: true);
        $this->assertTrue($due());
        $this->detect();
        $this->assertSame([], $this->recurrences());
    }

    public function test_following_an_expense_whose_price_already_went_up_asks_about_it_at_once(): void
    {
        // The price went up before anybody decided anything: nothing is asked about a mere proposal.
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1499]);
        $this->detect();
        $this->assertSame([['subscription', 'open', '2026-06-05', -1499]], $this->alerts());
        $due = fn (): bool => DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null;
        $this->assertFalse($due());

        // Followed: its account is to be worked out again, and the next page that opens asks about the price.
        Recurrence::query()->sole()->confirm(fixedCharge: false, subscription: true);
        $this->assertTrue($due());
        Detector::refreshVisible();
        // The question about a proposal that is one no longer goes away; the price is asked about.
        $this->assertSame([['price_increase', 'open', '2026-06-05', -1499]], $this->alerts());
        // No longer followed: the question that nobody answered goes with it.
        Recurrence::query()->sole()->reject();
        $this->assertTrue($due());
        Detector::refreshVisible();
        $this->assertSame([], $this->alerts());
    }

    public function test_a_price_that_goes_up_is_one_alert_with_its_figures(): void
    {
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-02-05' => -1349, '2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349]);
        $this->detect();
        $streamflix = Recurrence::query()->sole();
        $streamflix->confirm(fixedCharge: false, subscription: true);
        Alert::query()->sole()->decide(AlertState::Confirmed);

        // 14,99 instead of 13,49 on the 5th of June.
        $raised = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-06-05' => -1499])[0];
        $this->detect();
        $this->detect();
        $this->assertSame([['subscription', 'confirmed', '2026-05-05', -1349], ['price_increase', 'open', '2026-06-05', -1499]], $this->alerts());
        $alert = Alert::query()->where('type', 'price_increase')->sole();
        // 1,50 more a month, 18,00 more a year.
        $this->assertSame(['from' => 1349, 'monthly' => 150, 'name' => 'Streamflix', 'to' => 1499, 'yearly' => 1800], $this->details($alert));
        $this->assertSame([$streamflix->id, $raised->id], [$alert->recurrence_id, $alert->transaction_id]);

        // Rejected by a person: not raised again, whatever is worked out.
        $alert->decide(AlertState::Rejected);
        $this->detect();
        $this->assertSame(['price_increase', 'rejected', '2026-06-05', -1499], $this->alerts()[1]);
        $this->assertSame([$this->alice->id, true], [$alert->refresh()->decided_by, $alert->decided_at !== null]);
        $this->assertSame(2, DB::table('alerts')->count());
    }

    public function test_an_increase_is_not_hidden_by_a_lower_payment_but_by_a_return_to_the_old_price(): void
    {
        // 10,00, then 12,00 from the 6th of April; 11,00 on the 5th of June.
        $this->pay($this->checking, 'PRLV SEPA JOURNAL DU SOIR', ['2026-02-05' => -1000, '2026-03-05' => -1000, '2026-04-06' => -1200, '2026-05-05' => -1200]);
        $this->detect();
        Recurrence::query()->sole()->confirm(fixedCharge: false, subscription: true);
        $this->detect();
        $this->assertSame([['price_increase', 'open', '2026-04-06', -1200]], $this->alerts());
        $lower = $this->pay($this->checking, 'PRLV SEPA JOURNAL DU SOIR', ['2026-06-05' => -1100])[0];
        $this->detect();
        // Still more than the 10,00 of before: the increase of April is still a question.
        $this->assertSame([['price_increase', 'open', '2026-04-06', -1200]], $this->alerts());
        $this->assertSame(['from' => 1000, 'monthly' => 200, 'name' => 'Journal Du Soir', 'to' => 1200, 'yearly' => 2400], $this->details(Alert::query()->sole()));

        // Back to 10,00 instead: what is paid now is the old price, there is nothing left to ask.
        $lower->refresh()->update(['amount_cents' => -1000]);
        $this->detect();
        $this->assertSame([], $this->alerts());

        // Every week 10,00, then 12,00; one payment of 6,00 — a one-off, the next is 12,00 again — hides nothing.
        $this->pay($this->savings, 'CARTE PANIER DE LEGUMES', ['2026-04-27' => -1000, '2026-05-04' => -1000, '2026-05-11' => -1200, '2026-05-18' => -1200, '2026-05-25' => -1200, '2026-06-01' => -600, '2026-06-08' => -1200]);
        $this->detect($this->savings);
        Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $this->savings->id)->sole()->confirm(fixedCharge: false, subscription: false);
        $this->detect($this->savings);
        $this->assertSame([['price_increase', 'open', '2026-05-11', -1200]], $this->alerts($this->savings));
    }

    public function test_two_payments_on_one_day_break_nothing_and_decide_nothing_by_their_order(): void
    {
        // A subscription debited twice on the 5th of June: the rhythm holds, the proposal stays, with its five payments.
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->detect();
        $twice = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-06-05' => -1349])[0];
        $this->detect();
        $this->assertSame([['Streamflix', 'monthly', 'proposed', null, true]], $this->recurrences());
        $this->assertSame(['frequency' => 'monthly', 'name' => 'Streamflix', 'payments' => 5, 'steady' => true], $this->details(Alert::query()->sole()));
        $twice->delete();

        // Five purchases of 10,00, then 10,00 and 60,00 on the same day: 60,00 is compared with the five days before,
        // never with its neighbour of the day — whichever of the two lines was written first.
        foreach ([[-1000, -6000], [-6000, -1000]] as $at => $order) {
            $label = 'CARTE KIOSQUE '.['NORD', 'SUD'][$at];
            $this->pay($this->checking, $label, ['2026-01-12' => -1000, '2026-02-12' => -1000, '2026-03-17' => -1000, '2026-04-21' => -1000, '2026-05-30' => -1000]);
            foreach ($order as $cents) {
                $this->pay($this->checking, $label, ['2026-06-10' => $cents]);
            }
        }
        $this->detect();
        $unusual = Alert::query()->where('type', 'unusual_payment')->orderBy('id')->get();
        $this->assertSame([[-6000, ['count' => 5, 'highest' => 1000, 'median' => 1000]], [-6000, ['count' => 5, 'highest' => 1000, 'median' => 1000]]], $unusual->map(fn (Alert $alert) => [$alert->amount_cents, $this->details($alert)])->all());
    }

    public function test_a_line_dated_after_today_is_not_a_payment_yet(): void
    {
        // Four payments of 13,49, and a line entered in advance for the 6th of July, at 15,99: one of those
        // entered before a day to come was refused (AD-022). No path writes one any more, so it is entered
        // on a past day, then dated straight in the database.
        $lines = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349, '2026-06-14' => -1599]);
        DB::table('transactions')->where('id', $lines[4]->id)->update(['booked_on' => '2026-07-06']);
        $this->detect();
        Recurrence::query()->sole()->confirm(fixedCharge: true, subscription: true);
        $this->detect();
        // Nothing is asked about a price nobody paid yet, and what the pages tell stops today: 4 × 13,49 paid.
        $this->assertSame([], $this->alerts());
        $row = Overview::of(null, $this->today)[0];
        $this->assertSame([4, '2026-06-05', 1349, 5396, 1349, 16188, []], [$row['count'], $row['last_on'], $row['last'], $row['paid'], $row['monthly'], $row['yearly'], $row['changes']]);
        // The line is kept as it is, and counts nowhere before its day: July has no fixed charge yet (AD-022).
        $this->assertSame('2026-07-06', DB::table('transactions')->where('id', $lines[4]->id)->value('booked_on'));
        $this->assertSame(0, Analysis::totals(Period::month(2026, 7))['fixed_charges']);

        // On its day it is a payment, a fixed charge of July, and its price a question — without anything
        // being written in between. The day changed: her three accounts are due, once.
        $this->travelTo('2026-07-06 09:00');
        $this->assertSame(-1599, Analysis::totals(Period::month(2026, 7))['fixed_charges']);
        $this->assertSame(3, Detector::refreshVisible());
        $this->assertSame([['price_increase', 'open', '2026-07-06', -1599]], $this->alerts());
        $this->assertSame(0, Detector::refreshVisible(), 'Worked out today already: nothing is due.');
    }

    public function test_time_alone_makes_an_account_due_once_a_day(): void
    {
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        // Her three accounts are worked out once; asked again the same day, nothing is due.
        $this->assertSame(3, Detector::refreshVisible());
        $this->assertSame([[['Streamflix', 'monthly', 'proposed', null, true]], 0], [$this->recurrences(), Detector::refreshVisible()]);

        // 88 days after its last payment — more than twice 35 —, the proposal is no longer one, and its question goes:
        // nothing was written in the register, the day alone made the accounts due.
        $this->travelTo('2026-09-01 08:00');
        $this->assertSame(3, Detector::refreshVisible());
        $this->assertSame([[], []], [$this->recurrences(), $this->alerts()]);
    }

    public function test_a_question_answered_about_a_proposal_is_not_asked_again_when_the_proposal_comes_back(): void
    {
        $lines = $this->pay($this->joint, 'PRLV SEPA BAILLEUR EXEMPLE', ['2026-04-06' => -78000, '2026-05-05' => -78000, '2026-06-05' => -78000]);
        $this->detect($this->joint);
        $alert = Alert::query()->sole();
        $proposal = Recurrence::query()->sole();
        // Bob has seen it, and leaves the decision for later.
        $this->actingAs($this->bob);
        $alert->decide(AlertState::Handled);
        $this->actingAs($this->alice);

        // A payment removed: two are too few, the proposal goes — not what Bob answered.
        $lines[0]->delete();
        $this->detect($this->joint);
        $this->assertSame([[], [['subscription', 'handled', '2026-06-05', -78000]]], [$this->recurrences($this->joint), $this->alerts($this->joint)]);
        // Restored: proposed again, by another row; the same alert, still answered by Bob, points to it.
        $lines[0]->restore();
        $this->detect($this->joint);
        $again = Recurrence::query()->sole();
        $this->assertNotSame($proposal->id, $again->id);
        $this->assertSame([[$alert->id, 'handled', $this->bob->id, $again->id]], DB::table('alerts')->get()->map(fn (object $row) => [$row->id, $row->state, $row->decided_by, $row->recurrence_id])->all());
    }

    public function test_an_alert_does_not_stay_on_an_account_its_line_left(): void
    {
        $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-01-10' => -3500, '2026-02-07' => -6000, '2026-02-28' => -8000, '2026-03-21' => -12000, '2026-04-11' => -4500, '2026-05-23' => -7000]);
        $high = $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-06-13' => -30000])[0];
        $this->detect();
        $this->assertSame([['unusual_payment', 'open', '2026-06-13', -30000]], $this->alerts());
        $move = function (Account $to) use ($high): void {
            $high->refresh()->account_id = $to->id;
            $high->save();
        };

        // The line belonged to her savings account: moved there, it has no history to stand out from, and the
        // question asked on the first account goes — whichever of the two accounts is worked out first.
        $move($this->savings);
        Detector::refreshVisible();
        $this->assertSame([[], []], [$this->alerts(), $this->alerts($this->savings)]);

        // Answered before the line left, an alert is kept, out of sight while the line is away.
        $move($this->checking);
        Detector::refreshVisible();
        Alert::query()->sole()->decide(AlertState::Confirmed);
        $move($this->savings);
        Detector::refreshVisible();
        $this->assertSame([[['unusual_payment', 'confirmed', '2026-06-13', -30000]], 0], [$this->alerts(), Alert::query()->standing()->count()]);
        $move($this->checking);
        $this->assertSame(1, Alert::query()->standing()->count());
    }

    public function test_a_payment_belongs_to_one_followed_expense_at_most(): void
    {
        // Two phone plans under one label: 19,99 on the 5th, 20,99 on the 20th.
        $this->pay($this->checking, 'PRLV SEPA TELCO MOBILE', ['2026-03-05' => -1999, '2026-04-06' => -1999, '2026-05-05' => -1999, '2026-06-05' => -1999]);
        $this->pay($this->checking, 'PRLV SEPA TELCO MOBILE', ['2026-02-20' => -2099, '2026-03-20' => -2099, '2026-04-20' => -2099, '2026-05-20' => -2099]);
        $this->detect();
        $this->assertSame([['Telco Mobile', 'monthly', 'proposed', -2099, true], ['Telco Mobile', 'monthly', 'proposed', -1999, true]], $this->recurrences());
        Recurrence::query()->get()->each->confirm(fixedCharge: true, subscription: true);

        // Each has its four payments, its last amount and its cost: 4 × 20,99 and 4 × 19,99. May: 19,99 + 20,99, two payments.
        $rows = collect(Overview::of(null, $this->today))->sortBy('last')->values();
        $this->assertSame([[4, 1999, 7996], [4, 2099, 8396]], $rows->map(fn (array $row) => [$row['count'], $row['last'], $row['paid']])->all());
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([-4098, 2, -4098, 2], [$may['fixed_charges'], $may['fixed_count'], $may['subscriptions'], $may['subscription_count']]);

        // The whole label cannot be followed beside them, nor one amount beside a label followed whole.
        $whole = new Recurrence(['name' => 'Tout Telco', 'frequency' => Frequency::Monthly]);
        $whole->forceFill(['account_id' => $this->checking->id, 'label_key' => 'TELCO MOBILE', 'amount_cents' => null, 'state' => RecurrenceState::Proposed, 'origin' => 'manual']);
        try {
            $whole->confirm(fixedCharge: false, subscription: true);
            $this->fail('A label followed amount by amount was followed whole as well.');
        } catch (DomainException $refusal) {
            $this->assertStringContainsString('déjà suivis à part', $refusal->getMessage());
        }
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->detect();
        Recurrence::query()->where('label_key', 'STREAMFLIX')->sole()->confirm(fixedCharge: false, subscription: true);
        $one = new Recurrence(['name' => 'Streamflix seul', 'frequency' => Frequency::Monthly]);
        $one->forceFill(['account_id' => $this->checking->id, 'label_key' => 'STREAMFLIX', 'amount_cents' => -1349, 'state' => RecurrenceState::Proposed, 'origin' => 'manual']);
        try {
            $one->confirm(fixedCharge: false, subscription: true);
            $this->fail('A label followed whole was followed for one amount as well.');
        } catch (DomainException $refusal) {
            $this->assertStringContainsString('Tous les paiements de ce libellé sont déjà suivis par « Streamflix »', $refusal->getMessage());
        }
        $this->assertSame(3, DB::table('recurrences')->count());
    }

    public function test_what_is_no_price_increase(): void
    {
        // A one-off: twice the price in May, back to the price in June. While only May is known, it is asked; then it goes.
        $this->pay($this->checking, 'PRLV SEPA JOURNAL DU MATIN', ['2026-02-10' => -999, '2026-03-10' => -999, '2026-04-10' => -999, '2026-05-11' => -1998]);
        // A price that went down.
        $this->pay($this->checking, 'PRLV SEPA FORFAIT MOBILE', ['2026-03-20' => -1999, '2026-04-20' => -1999, '2026-05-20' => -999, '2026-06-12' => -999]);
        // A charge whose amount varies every time has no price to go up.
        $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-03-12' => -6137, '2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -9990]);
        // A price that went up long ago: more than 90 days before the 15th of June.
        $this->pay($this->checking, 'PRLV SEPA SALLE DE SPORT', ['2026-01-03' => -2990, '2026-02-03' => -2990, '2026-03-03' => -3290, '2026-04-03' => -3290, '2026-05-04' => -3290, '2026-06-03' => -3290]);
        // A price that went up, on a proposal nobody confirmed: nothing is watched yet.
        $this->pay($this->checking, 'PRLV SEPA CLOUD PHOTOS', ['2026-03-07' => -299, '2026-04-07' => -299, '2026-05-07' => -299, '2026-06-08' => -399]);
        $this->detect();
        Recurrence::query()->where('label_key', '!=', 'CLOUD PHOTOS')->get()->each->confirm(fixedCharge: false, subscription: true);
        Alert::query()->get()->each->decide(AlertState::Handled);

        $this->detect();
        $this->assertSame([['price_increase', 'open', '2026-05-11', -1998]], array_values(array_filter($this->alerts(), fn (array $alert) => $alert[1] === 'open')));

        // June comes at the old price: May was a one-off, and the open alert goes.
        $this->pay($this->checking, 'PRLV SEPA JOURNAL DU MATIN', ['2026-06-10' => -999]);
        $this->detect();
        $this->assertSame([], array_values(array_filter($this->alerts(), fn (array $alert) => $alert[1] === 'open')));
        $this->assertSame(0, DB::table('alerts')->where('type', 'price_increase')->count());
    }

    public function test_an_unusually_high_payment_is_one_alert_with_what_it_was_compared_with(): void
    {
        // Seven payments at one shop since January: median 70,00, highest 150,00 — paid in January, when two payments were no history.
        $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-01-10' => -3500, '2026-01-24' => -15000, '2026-02-07' => -6000, '2026-02-28' => -8000, '2026-03-21' => -12000, '2026-04-11' => -4500, '2026-05-23' => -7000]);
        // 160,00 on the 13th of June.
        $high = $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-06-13' => -16000])[0];
        // A new shop, 900,00 at once: no history, no alert.
        $this->pay($this->checking, 'CARTE MEUBLES ET DECO', ['2026-06-09' => -90000]);
        // 400,00 after five small payments — but on the 1st of March, more than 90 days ago.
        $this->pay($this->checking, 'CARTE OUTILS ET COMPAGNIE', ['2025-10-05' => -2000, '2025-11-08' => -2500, '2025-12-06' => -1800, '2026-01-17' => -2200, '2026-02-14' => -2100, '2026-03-01' => -40000]);

        $this->detect();
        $this->detect();

        $this->assertSame([['unusual_payment', 'open', '2026-06-13', -16000]], $this->alerts());
        $alert = Alert::query()->sole();
        $this->assertSame([$high->id, ['count' => 7, 'highest' => 15000, 'median' => 7000]], [$alert->transaction_id, $this->details($alert)]);

        // Said to be exceptional: it is no habit, the alert goes, and it is not counted among the habits of the shop.
        $high->refresh()->forceFill(['exceptional' => true])->save();
        $this->detect();
        $this->assertSame([], $this->alerts());
        // 155,00 the next day is then compared with the same seven payments.
        $next = $this->pay($this->checking, 'CARTE HYPER DU CENTRE', ['2026-06-14' => -15500])[0];
        $this->detect();
        $this->assertSame(['count' => 7, 'highest' => 15000, 'median' => 7000], $this->details(Alert::query()->where('transaction_id', $next->id)->sole()));
        // Removed, the line takes its alert out of sight; restored, the alert is back — the same one.
        $id = Alert::query()->sole()->id;
        $next->delete();
        $this->assertSame(0, Alert::query()->standing()->count());
        $next->restore();
        $this->detect();
        $this->assertSame([$id], Alert::query()->standing()->pluck('id')->all());

        // Still a question, the alert tells the facts as they are now: the payment of 120,00 said exceptional,
        // six are left to compare with — 35, 45, 60, 70, 80 and 150: median 65,00.
        Transaction::query()->where('amount_cents', -12000)->sole()->forceFill(['exceptional' => true])->save();
        $this->detect();
        $this->assertSame([[$id], ['count' => 6, 'highest' => 15000, 'median' => 6500]], [Alert::query()->pluck('id')->all(), $this->details(Alert::query()->sole())]);
        // Answered, it keeps the figures it was answered on, whatever the lines become.
        Alert::query()->sole()->decide(AlertState::Handled);
        Transaction::query()->where('amount_cents', -4500)->sole()->forceFill(['exceptional' => true])->save();
        $this->detect();
        $this->assertSame([['unusual_payment', 'handled', '2026-06-14', -15500]], $this->alerts());
        $this->assertSame(['count' => 6, 'highest' => 15000, 'median' => 6500], $this->details(Alert::query()->sole()));
    }

    public function test_a_category_that_stands_out_in_a_month_is_one_alert_per_account(): void
    {
        $this->travelTo('2026-06-15 12:00');
        // Food was bought in February, March and April: the months to compare May with. Earlier months hold none.
        $groceries = $this->category('food.groceries');
        $restaurants = $this->category('food.restaurants');
        $spend = function (Account $account, string $day, int $cents, Category $category) {
            $line = Transaction::factory()->on($account)->create(['booked_on' => $day, 'amount_cents' => $cents, 'label' => 'Zq'.chr(97 + random_int(0, 25)).chr(97 + random_int(0, 25)).chr(97 + random_int(0, 25)).chr(97 + random_int(0, 25))]);
            $line->categorise($category);

            return $line;
        };
        // Food: 300,00 in February, 320,00 in March, 280,00 in April — median 300,00 — then 500,00 in May.
        $spend($this->checking, '2026-02-10', -30000, $groceries);
        $spend($this->checking, '2026-03-10', -25000, $groceries);
        $spend($this->checking, '2026-03-20', -7000, $restaurants);
        $spend($this->checking, '2026-04-10', -29000, $groceries);
        $spend($this->checking, '2026-04-25', 1000, $groceries);   // a refund: 290,00 - 10,00
        $spend($this->checking, '2026-05-05', -26000, $groceries);
        $big = $spend($this->checking, '2026-05-20', -24000, $restaurants);
        // Fuel: 60,00 a month, then 100,00 — more than one and a half times, but only 40,00 more.
        foreach (['2026-02-15' => -6000, '2026-03-15' => -6000, '2026-04-15' => -6000, '2026-05-15' => -10000] as $day => $cents) {
            $spend($this->checking, $day, $cents, $this->category('transport.fuel'));
        }

        $this->detect();
        $this->detect();

        $this->assertSame([['category_increase', 'open', '2026-05-31', -50000]], $this->alerts());
        $alert = Alert::query()->sole();
        $this->assertSame([$this->category('food')->id, ['median' => 30000, 'month' => '2026-05', 'months' => 3]], [$alert->category_id, $this->details($alert)]);
        $this->assertNull($alert->transaction_id);
        // Its one rarer action is no group: « Vu » stays on its row, without a menu (REC-007, S1-B).
        Livewire::actingAs($this->alice)->test(Alerts::class)
            ->assertSeeHtml('<button type="button" class="link" wire:click="decide(\''.$alert->id.'\', \'handled\')">Vu</button>')
            ->assertDontSeeHtml('actions-alert-'.$alert->id);

        // The 240,00 dinner is said to be exceptional: May is 260,00 of ordinary food, and the alert goes.
        $big->refresh()->forceFill(['exceptional' => true])->save();
        $this->detect();
        $this->assertSame([], $this->alerts());
        // Ordinary again, and dealt with by a person: it stays, dealt with, and is not raised a second time.
        $big->refresh()->forceFill(['exceptional' => false])->save();
        $this->detect();
        Alert::query()->sole()->decide(AlertState::Handled);
        $this->detect();
        $this->assertSame([['category_increase', 'handled', '2026-05-31', -50000]], $this->alerts());

        // On an account known since the end of March, April alone is no reference, however high May is.
        $recent = Account::factory()->ownedBy($this->alice)->opening(0, '2026-03-31')->create();
        $spend($recent, '2026-04-10', -10000, $groceries);
        $spend($recent, '2026-05-10', -90000, $groceries);
        $this->detect($recent);
        $this->assertSame([], $this->alerts($recent));
    }

    public function test_nothing_of_a_private_account_shows_or_acts_anywhere_else(): void
    {
        // The same service paid from Alice's private account, three times, and once from the joint account.
        $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->pay($this->joint, 'PRLV SEPA STREAMFLIX', ['2026-06-06' => -1349]);
        // And a monthly charge of the joint account, of which Alice's private account holds one line.
        $this->pay($this->joint, 'PRLV SEPA ELECTRA ENERGIE', ['2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -7090]);
        $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-06-13' => -4000]);
        $this->actingAs($this->bob);
        $this->pay($this->bobChecking, 'PRLV SEPA STREAMFLIX', ['2026-05-07' => -1349, '2026-06-07' => -1349]);

        // Bob asks for everything he sees to be worked out: the joint account and his own, not Alice's.
        $this->assertSame(2, Detector::refreshVisible(today: $this->today));
        $this->assertSame(['Compte commun' => '2026-06-15', 'Courant Alice' => null, 'Courant Bob' => '2026-06-15'], DB::table('accounts')->whereIn('id', [$this->checking->id, $this->joint->id, $this->bobChecking->id])->orderBy('name')->pluck('detected_on', 'name')->all());
        // Each account is read alone: one payment on the joint account and two on Bob's say nothing, whatever Alice's holds.
        $this->assertSame([['Electra Energie', 'monthly', 'proposed', null, false]], $this->recurrences($this->joint));
        $this->assertSame([[], []], [$this->recurrences($this->bobChecking), $this->recurrences($this->checking)]);
        $this->assertSame(['Electra Energie'], Recurrence::query()->pluck('name')->all());
        $this->assertSame(['recurrence'], Alert::query()->get()->map(fn (Alert $alert) => $alert->type->value)->all());
        // He decides on the joint account, and his name is kept for the other members.
        Recurrence::query()->sole()->confirm(fixedCharge: true, subscription: false);

        // Alice has her own proposal, which Bob never sees, and reads who confirmed the joint one.
        $this->actingAs($this->alice);
        Detector::refreshVisible(today: $this->today);
        $this->assertSame([['Streamflix', 'monthly', 'proposed', null, true]], $this->recurrences($this->checking));
        $this->assertSame(['Bob Martin', 'confirmée, charge fixe'], [Recurrence::query()->where('account_id', $this->joint->id)->sole()->history[0]['name'], Recurrence::query()->where('account_id', $this->joint->id)->sole()->history[0]['action']]);
        $private = Recurrence::query()->where('account_id', $this->checking->id)->sole();
        $privateAlert = Alert::query()->where('account_id', $this->checking->id)->sole();
        // The joint charge holds the payments of the joint account only: her private line of the same label is not one.
        $this->assertSame([-8420, -5510, -7090], Recurrence::query()->where('account_id', $this->joint->id)->sole()->payments()->pluck('amount_cents')->all());

        foreach ([$this->bob, User::factory()->inHousehold(Household::factory()->create())->create(), User::factory()->admin()->create()] as $other) {
            $this->actingAs($other);
            $this->assertNull(Recurrence::query()->find($private->id));
            $this->assertNull(Alert::query()->find($privateAlert->id));
            $this->assertSame(0, Recurrence::query()->where('account_id', $this->checking->id)->count());
            $this->assertSame(0, Alert::query()->where('account_id', $this->checking->id)->count());
            $this->assertSame($other->is($this->bob) ? 1 : 0, Recurrence::query()->count());
        }
        // Without anybody signed in, nothing at all.
        $this->app['auth']->forgetGuards();
        $this->assertSame([0, 0], [Recurrence::query()->count(), Alert::query()->count()]);
    }
}
