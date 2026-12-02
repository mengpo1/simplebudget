<?php

namespace Tests\Feature\Recurring;

use App\Finance\Analysis;
use App\Finance\Period;
use App\Models\Account;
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
 * What is left after fixed charges, once recurring expenses are followed (docs/FINANCE.md R-20, R-23;
 * DF-021): the fixed charges of a period are the payments really made in it that a person marked by
 * hand, or that belong to a recurring expense followed as a fixed charge — unless a person said
 * otherwise of a line. Nothing proposed counts; nothing is spread over months; nothing is forecast.
 *
 * Synthetic register read on 15 June 2026; every expected amount is added up by hand in the comments.
 */
class FixedChargesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $checking;

    private Account $joint;

    /** @var array<string, list<Transaction>> */
    private array $paid = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-31')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(300000, '2026-01-31')->create(['name' => 'Compte commun']);
        $this->actingAs($this->alice);

        // Every month: 2 500,00 of salary, a subscription at 13,49, electricity for another amount each time — and the rent on the joint account.
        $this->paid['salary'] = $this->pay($this->checking, 'VIR SEPA EMPLOYEUR EXEMPLE', ['2026-03-27' => 250000, '2026-04-28' => 250000, '2026-05-28' => 250000]);
        $this->paid['streamflix'] = $this->pay($this->checking, 'PRLV SEPA STREAMFLIX', ['2026-03-05' => -1349, '2026-04-06' => -1349, '2026-05-05' => -1349, '2026-06-05' => -1349]);
        $this->paid['electra'] = $this->pay($this->checking, 'PRLV SEPA ELECTRA ENERGIE', ['2026-03-12' => -6137, '2026-04-13' => -8420, '2026-05-12' => -5510, '2026-06-12' => -7090]);
        $this->paid['rent'] = $this->pay($this->joint, 'PRLV SEPA BAILLEUR EXEMPLE', ['2026-03-05' => -78000, '2026-04-06' => -78000, '2026-05-05' => -78000, '2026-06-05' => -78000]);
        // In May, two more expenses: one marked by hand as a fixed charge, as LOT-04 allowed, and one that is nothing special.
        $this->paid['other'] = $this->pay($this->checking, 'CARTE ASSUREUR ZED', ['2026-05-20' => -3000]);
        $this->paid['other'][0]->markFixed(true);
        $this->pay($this->checking, 'CARTE EPICERIE ZED', ['2026-05-22' => -4000]);
        Detector::refreshVisible();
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

    private function recurrence(string $key): Recurrence
    {
        return Recurrence::query()->where('label_key', $key)->sole();
    }

    /**
     * @param  list<Account>|null  $accounts
     * @return array{0: int, 1: int, 2: ?int} fixed charges, how many, and what is left after them
     */
    private function fixed(int $month, ?array $accounts = null): array
    {
        $totals = Analysis::totals(Period::month(2026, $month), $accounts);

        return [$totals['fixed_charges'], $totals['fixed_count'], $totals['left_after_fixed_charges']];
    }

    public function test_only_what_a_person_confirmed_or_marked_counts_and_each_payment_in_its_month(): void
    {
        // Three recurring expenses are proposed. Proposed is nothing: May holds the one mark made by hand. 2 500,00 - 30,00.
        $this->assertSame(3, Recurrence::query()->where('state', 'proposed')->count());
        $this->assertSame([-3000, 1, 247000], $this->fixed(5));
        $this->assertSame([0, 0, null], $this->fixed(4));

        // The rent is confirmed as a fixed charge: its payments count, those of the past months too. May: 30,00 + 780,00.
        $this->recurrence('BAILLEUR EXEMPLE')->confirm(fixedCharge: true, subscription: false);
        $this->assertSame([-81000, 2, 169000], $this->fixed(5));
        $this->assertSame([-78000, 1, 172000], $this->fixed(4));
        $this->assertSame([-78000, 1, 172000], $this->fixed(3));
        // June has no income yet: what is left is the fixed charge alone, below zero.
        $this->assertSame([-78000, 1, -78000], $this->fixed(6));
        // Nothing was written in the register, and no line holds a mark it did not have.
        $this->assertSame(17, DB::table('transactions')->count());
        $this->assertSame(1, DB::table('transactions')->whereNotNull('fixed_charge')->count());

        // Electricity too, whatever its amount: each month for what was really paid. May: 30,00 + 780,00 + 55,10.
        $this->recurrence('ELECTRA ENERGIE')->confirm(fixedCharge: true, subscription: false);
        $this->assertSame([-86510, 3, 163490], $this->fixed(5));
        $this->assertSame([-86420, 2, 163580], $this->fixed(4));   // 780,00 + 84,20
        // The subscription is followed as a subscription only: it is no fixed charge.
        $this->recurrence('STREAMFLIX')->confirm(fixedCharge: false, subscription: true);
        $this->assertSame([-86510, 3, 163490], $this->fixed(5));
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([-1349, 1], [$may['subscriptions'], $may['subscription_count']]);
        // The indicators stay three different figures: flows 2 500,00 - 13,49 - 55,10 - 780,00 - 30,00 - 40,00 = 1 581,41.
        $this->assertSame(158141, $may['flow_balance']);
        $this->assertNotSame($may['flow_balance'], $may['left_after_fixed_charges']);

        // Over the three months that are over: 3 × 780,00 + 61,37 + 84,20 + 55,10 + 30,00 = 2 570,67; 7 500,00 received.
        $spring = Analysis::totals(Period::between('2026-03-01', '2026-05-31'));
        $this->assertSame([-257067, 7, 492933], [$spring['fixed_charges'], $spring['fixed_count'], $spring['left_after_fixed_charges']]);
        // On her private account alone, the rent is not there: 61,37 + 84,20 + 55,10 + 30,00.
        $private = Analysis::totals(Period::between('2026-03-01', '2026-05-31'), [$this->checking]);
        $this->assertSame([-23067, 4, 726933], [$private['fixed_charges'], $private['fixed_count'], $private['left_after_fixed_charges']]);
    }

    public function test_what_a_person_says_of_one_payment_comes_before_what_it_belongs_to(): void
    {
        $rent = $this->recurrence('BAILLEUR EXEMPLE');
        $rent->confirm(fixedCharge: true, subscription: false);
        $may = $this->paid['rent'][2];
        $versions = fn () => DB::table('transaction_versions')->where('transaction_id', $may->id)->orderBy('id')->pluck('fixed_charge')->all();

        // The payment of May is said not to be a fixed charge: 30,00 is left in May, the other months do not move.
        $may->markFixed(false);
        $this->assertFalse($may->refresh()->fixed_charge);
        $this->assertSame([-3000, 1, 247000], $this->fixed(5));
        $this->assertSame([-78000, 1, 172000], $this->fixed(4));
        // Said again to be one: nothing more is said of the line, it follows the rent again.
        $may->markFixed(true);
        $this->assertNull($may->refresh()->fixed_charge);
        $this->assertSame([-81000, 2, 169000], $this->fixed(5));
        $this->assertSame([null, false, null], $versions(), 'Each word said of the line is kept in its history.');

        // A mark made by hand stays whatever becomes of the recurring expense: refused, the rent no longer
        // counts, except the payment of April that a person marked.
        $this->paid['rent'][1]->markFixed(false);
        $this->paid['rent'][1]->refresh()->forceFill(['fixed_charge' => true])->save();
        $rent->reject();
        $this->assertSame([-78000, 1, 172000], $this->fixed(4));
        $this->assertSame([-3000, 1, 247000], $this->fixed(5));
        $this->assertSame([0, 0, null], $this->fixed(3));

        // Taking back a mark made on a line that nothing holds leaves nothing said.
        $this->paid['other'][0]->markFixed(false);
        $this->assertNull($this->paid['other'][0]->refresh()->fixed_charge);
        $this->assertSame([0, 0, null], $this->fixed(5));
    }

    public function test_a_charge_no_longer_followed_keeps_its_past(): void
    {
        $rent = $this->recurrence('BAILLEUR EXEMPLE');
        $rent->confirm(fixedCharge: true, subscription: false);
        $this->assertSame([-78000, 1, -78000], $this->fixed(6));

        // Followed until the end of May: what was paid until then is still a fixed charge, June's payment is not.
        $rent->stop(CarbonImmutable::parse('2026-05-31'));
        $this->assertSame([-81000, 2, 169000], $this->fixed(5));
        $this->assertSame([-78000, 1, 172000], $this->fixed(4));
        $this->assertSame([0, 0, null], $this->fixed(6));
        // Followed again: June counts again.
        $rent->resume();
        $this->assertSame([-78000, 1, -78000], $this->fixed(6));
    }

    public function test_a_payment_that_is_no_expense_is_no_fixed_charge(): void
    {
        $this->recurrence('BAILLEUR EXEMPLE')->confirm(fixedCharge: true, subscription: false);
        $this->recurrence('ELECTRA ENERGIE')->confirm(fixedCharge: true, subscription: true);

        // The electricity of May turns out to be money sent to an account that is not tracked: a transfer, no expense.
        Transfer::ofSingleLeg($this->paid['electra'][2], confirmed: true);
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([-81000, 2, -5510], [$may['fixed_charges'], $may['fixed_count'], $may['funds_out']]);
        $this->assertSame(0, $may['subscriptions']);
        // A refund under the label of a fixed charge is no payment of it: 10,00 back from the landlord is income by its sign.
        $this->pay($this->joint, 'PRLV SEPA BAILLEUR EXEMPLE', ['2026-05-25' => 1000]);
        $this->assertSame([-81000, 2], [Analysis::totals(Period::month(2026, 5))['fixed_charges'], Analysis::totals(Period::month(2026, 5))['fixed_count']]);
        // The rent of April is classed by hand as income given back; the other payments of the label, which
        // nobody classed, follow it (R-18). None of them is an expense any more, hence none a fixed charge:
        // April is 2 500,00 - 780,00 received and 84,20 of electricity; May keeps its mark made by hand.
        $income = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', 'other-income')->sole();
        $this->paid['rent'][1]->categorise($income);
        $april = Analysis::totals(Period::month(2026, 4));
        $this->assertSame([172000, -8420, 1, 163580], [$april['income'], $april['fixed_charges'], $april['fixed_count'], $april['left_after_fixed_charges']]);
        $this->assertSame([-3000, 1], [Analysis::totals(Period::month(2026, 5))['fixed_charges'], Analysis::totals(Period::month(2026, 5))['fixed_count']]);
    }

    public function test_one_label_followed_for_one_amount_holds_the_payments_of_about_that_amount(): void
    {
        // A shop where one buys now and then, and which takes 6,99 every month.
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-03-08' => -699, '2026-04-08' => -699, '2026-05-08' => -699, '2026-06-08' => -699]);
        $this->pay($this->checking, 'CARTE AMAZIN MARKET', ['2026-04-02' => -1299, '2026-05-17' => -4500, '2026-05-30' => -720, '2026-05-31' => -760]);
        Detector::refreshVisible();
        $this->recurrence('AMAZIN MARKET')->confirm(fixedCharge: true, subscription: true);

        // May: the mark made by hand, 6,99, and 7,20 — 3 % more is about 6,99; 7,60, 8,7 % more, is not; 45,00 is a purchase.
        $this->assertSame([-3000 - 699 - 720, 3, 250000 - 4419], $this->fixed(5));
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([-1419, 2], [$may['subscriptions'], $may['subscription_count']]);
    }

    public function test_each_reader_counts_the_fixed_charges_of_the_accounts_they_see(): void
    {
        $this->recurrence('BAILLEUR EXEMPLE')->confirm(fixedCharge: true, subscription: false);
        $this->recurrence('ELECTRA ENERGIE')->confirm(fixedCharge: true, subscription: false);

        // Bob sees the joint account: the rent Alice confirmed is a fixed charge for him too; her electricity is not his to see.
        $this->actingAs($this->bob);
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([0, -78000, -78000, 1, -78000], [$may['income'], $may['expense'], $may['fixed_charges'], $may['fixed_count'], $may['left_after_fixed_charges']]);
        $this->assertSame(Analysis::totals(Period::month(2026, 5), [$this->joint]), Analysis::totals(Period::month(2026, 5), [$this->joint, $this->checking]));
        // Someone of another household, and an administrator: nothing.
        foreach ([User::factory()->inHousehold(Household::factory()->create())->create(), User::factory()->admin()->create()] as $other) {
            $this->actingAs($other);
            $nothing = Analysis::totals(Period::between('2026-01-01', '2026-12-31'), [$this->joint, $this->checking]);
            $this->assertSame([0, 0, null, 0], [$nothing['fixed_charges'], $nothing['fixed_count'], $nothing['left_after_fixed_charges'], $nothing['subscriptions']]);
        }
    }
}
