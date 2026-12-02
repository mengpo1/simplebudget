<?php

namespace Tests\Feature\Recurring;

use App\Enums\AccountType;
use App\Enums\AlertState;
use App\Enums\Frequency;
use App\Enums\RecurrenceState;
use App\Enums\TransactionKind;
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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->assertTrue((bool) DB::table('accounts')->where('id', $this->checking->id)->value('detection_due'));

        $this->detect();

        $this->assertSame([['Streamflix', 'monthly', 'proposed', null, true]], $this->recurrences());
        $this->assertSame([['subscription', 'open', '2026-06-05', -1349]], $this->alerts());
        $alert = Alert::query()->sole();
        $this->assertSame(['frequency' => 'monthly', 'name' => 'Streamflix', 'payments' => 4, 'steady' => true], $this->details($alert));
        $this->assertSame(Recurrence::query()->sole()->id, $alert->recurrence_id);
        $this->assertFalse((bool) DB::table('accounts')->where('id', $this->checking->id)->value('detection_due'));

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
        // Each holds its own payments, a few cents either way, and none of the purchases.
        [$quarterly, $monthly] = Recurrence::query()->orderBy('amount_cents')->get()->all();
        $this->assertSame([-4900, -4900, -4900], $quarterly->payments()->pluck('amount_cents')->all());
        $this->assertSame(['2026-03-08', '2026-04-08', '2026-05-08', '2026-06-08'], $monthly->payments()->get()->map(fn (Transaction $line) => $line->booked_on->toDateString())->all());
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-06-14' => -720]);   // 3 % more: still about 6,99
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-06-14' => -760]);   // 8,7 % more: something else
        $this->assertSame(5, $monthly->payments()->count());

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
        $this->assertTrue((bool) DB::table('accounts')->where('id', $this->checking->id)->value('detection_due'));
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
        $due = fn (): bool => (bool) DB::table('accounts')->where('id', $this->checking->id)->value('detection_due');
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
        $this->assertSame(['Compte commun' => false, 'Courant Alice' => true, 'Courant Bob' => false], DB::table('accounts')->whereIn('id', [$this->checking->id, $this->joint->id, $this->bobChecking->id])->orderBy('name')->pluck('detection_due', 'name')->all());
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
