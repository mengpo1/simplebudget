<?php

namespace Tests\Feature\Accounts;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Finance\Flows;
use App\Livewire\Accounts;
use App\Models\Account;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Accounts (AD-009, AD-010; docs/FINANCE.md R-03, R-11, R-12): created, changed, archived and brought
 * back by their owner only; compared with the balance observed at the bank. Amounts by hand.
 */
class AccountsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private User $carol;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create();
        $this->carol = User::factory()->create();   // no household
    }

    private function page(User $user): Testable
    {
        return Livewire::actingAs($user)->test(Accounts::class);
    }

    private function line(Account $account, int $cents, string $on): Transaction
    {
        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on]);
    }

    public function test_a_user_creates_private_and_joint_accounts(): void
    {
        $this->page($this->alice)
            ->set('new.name', '  Compte courant ')->set('new.opening_balance', '1 234,56')->set('new.opening_on', '2026-01-01')
            ->call('create')->assertHasNoErrors()->assertSee('Compte « Compte courant » créé.')
            ->set('new.name', 'Livret commun')->set('new.type', 'savings')->set('new.joint', true)
            ->call('create')->assertHasNoErrors();

        $this->actingAs($this->alice);
        $private = Account::query()->where('name', 'Compte courant')->sole();
        $joint = Account::query()->where('name', 'Livret commun')->sole();

        $this->assertSame([$this->alice->id, null, AccountType::Checking, 123456, '2026-01-01'],
            [$private->owner_id, $private->household_id, $private->type, $private->opening_balance_cents, $private->opening_balance_on->toDateString()]);
        $this->assertSame([$this->alice->id, $this->alice->household_id, AccountType::Savings, null, null],
            [$joint->owner_id, $joint->household_id, $joint->type, $joint->opening_balance_cents, $joint->opening_balance_on]);
        // AD-009: a random UUID (version 4), not a number that tells how many accounts exist.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $private->id);
        $this->assertSame(123456, $private->balanceOn(CarbonImmutable::parse('2026-06-30')));
        $this->assertNull($joint->balanceOn(), 'No opening balance: unknown, not zero.');

        // Bob, of the same household, sees the joint account only.
        $this->actingAs($this->bob);
        $this->assertSame(['Livret commun'], Account::query()->pluck('name')->all());
    }

    public function test_invalid_accounts_are_refused(): void
    {
        $page = $this->page($this->alice);

        $page->set('new.name', '')->call('create')->assertHasErrors('new.name');
        $page->set('new.name', 'Compte')->set('new.type', 'crypto')->call('create')->assertHasErrors('new.type');
        $page->set('new.type', 'checking')->set('new.opening_balance', '100')->set('new.opening_on', '')->call('create')->assertHasErrors('new.opening_on');
        $page->set('new.opening_balance', '')->set('new.opening_on', '2026-01-01')->call('create')->assertHasErrors('new.opening_on');
        $page->set('new.opening_balance', '12,345')->call('create')->assertHasErrors('new.opening_balance');   // never rounded
        $page->set('new.opening_balance', '100')->set('new.opening_on', '01/01/2026')->call('create')->assertHasErrors('new.opening_on');
        // Without a household there is nobody to share a joint account with.
        $this->page($this->carol)->set('new.name', 'Compte')->set('new.joint', true)->call('create')->assertHasErrors('new.joint');
        // A name is a text: a browser sending a list instead gets a refusal, not a failure.
        $this->page($this->alice)->set('new.name', ['Compte'])->call('create')->assertHasErrors('new.name');

        $this->assertSame(0, DB::table('accounts')->count());

        $account = Account::factory()->ownedBy($this->alice)->create(['name' => 'Courant']);
        $this->page($this->alice)->call('startEditing', $account->id)->set('edit.name', ['Autre'])->call('update')->assertHasErrors('edit.name');
        $this->assertSame('Courant', DB::table('accounts')->value('name'));
    }

    public function test_two_accounts_share_their_audience_only_when_the_same_people_see_both(): void
    {
        $household = $this->alice->household_id;
        $alicePrivate = Account::factory()->ownedBy($this->alice)->create();
        $aliceSavings = Account::factory()->ownedBy($this->alice)->create();
        $bobPrivate = Account::factory()->ownedBy($this->bob)->create();
        $carolPrivate = Account::factory()->ownedBy($this->carol)->create();
        $joint = Account::factory()->ownedBy($this->alice)->joint()->create();
        $otherJoint = Account::factory()->ownedBy($this->bob)->joint()->create();

        $this->assertSame([null, null, null, null, $household, $household],
            array_map(fn (Account $account) => $account->household_id, [$alicePrivate, $aliceSavings, $bobPrivate, $carolPrivate, $joint, $otherJoint]));

        $this->assertTrue($alicePrivate->sharesAudienceWith($aliceSavings), 'Two private accounts of one owner.');
        $this->assertTrue($joint->sharesAudienceWith($otherJoint), 'Two joint accounts of one household, whoever opened them.');
        // Private accounts carry no household: only their owner tells them apart.
        $this->assertFalse($alicePrivate->sharesAudienceWith($bobPrivate), 'Two private accounts of two members of one household.');
        $this->assertFalse($alicePrivate->sharesAudienceWith($carolPrivate), 'Two private accounts of strangers.');
        $this->assertFalse($bobPrivate->sharesAudienceWith($alicePrivate));
        $this->assertFalse($alicePrivate->sharesAudienceWith($joint), 'A private account and a joint one.');
        $this->assertFalse($joint->sharesAudienceWith($alicePrivate));
    }

    public function test_only_the_owner_changes_archives_and_brings_back_an_account(): void
    {
        $joint = Account::factory()->ownedBy($this->alice)->joint()->opening(20000, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->line($joint, -4000, '2026-01-10');

        // Bob uses the joint account but does not manage it; the page offers him no such action.
        $this->page($this->bob)->assertSee('Compte joint')->assertSee('Rapprocher')->assertDontSee('Archiver')->assertDontSee('Modifier')
            ->assertDontSee('Autres actions');
        // Its owner finds its two rarer actions behind « Autres actions »; on a private account, archiving alone stays
        // on the row (REC-007, S1).
        $private = Account::factory()->ownedBy($this->alice)->create(['name' => 'Livret seul']);
        $this->page($this->alice)
            ->assertSeeHtml('aria-label="Autres actions : Compte joint"')->assertDontSeeHtml('aria-label="Autres actions : Livret seul"')
            ->assertSeeHtml('<button type="button" class="link" wire:click="archive(\''.$private->id.'\')"')
            ->assertSeeHtml('popovertargetaction="hide" wire:click="archive(\''.$joint->id.'\')"');
        foreach ([['startEditing', $joint->id], ['archive', $joint->id], ['unarchive', $joint->id]] as $call) {
            $this->page($this->bob)->call(...$call)->assertForbidden();
        }
        $this->page($this->bob)->set('editingId', $joint->id)->set('edit.name', 'Pris par Bob')->call('update')->assertForbidden();

        // Alice, its owner, changes its name, its type and its opening balance.
        $this->page($this->alice)->call('startEditing', $joint->id)
            ->assertSet('edit.name', 'Compte joint')->assertSet('edit.opening_balance', '200,00')->assertSet('edit.opening_on', '2026-01-01')
            ->set('edit.name', 'Compte commun')->set('edit.type', 'savings')->set('edit.opening_balance', '250,00')
            ->call('update')->assertHasNoErrors();
        $joint->refresh();
        $this->assertSame(['Compte commun', AccountType::Savings, 25000], [$joint->name, $joint->type, $joint->opening_balance_cents]);
        $this->assertSame(21000, $joint->balanceOn(CarbonImmutable::parse('2026-01-31')));   // 250,00 - 40,00

        // Archived: out of the daily lists, history and balance intact; then back in service.
        $this->page($this->alice)->call('archive', $joint->id)->assertHasNoErrors();
        $this->assertTrue($joint->refresh()->isArchived());
        $this->assertSame(1, DB::table('transactions')->where('account_id', $joint->id)->whereNull('deleted_at')->count());
        $this->assertSame(21000, $joint->balanceOn(CarbonImmutable::parse('2026-01-31')));
        $this->actingAs($this->alice)->get('/')->assertOk()->assertDontSee('Compte commun');
        $this->get('/comptes')->assertOk()->assertSee('Comptes archivés');
        $this->page($this->bob)->set('showArchived', true)->assertSee('Compte commun')->assertDontSee('Remettre en service');

        $this->page($this->alice)->call('unarchive', $joint->id);
        $this->assertFalse($joint->refresh()->isArchived());
        // In the page itself, after the menu: « Accès rapide aux comptes » says the name too, and must not be what answers.
        $this->actingAs($this->alice)->get('/')->assertSeeInOrder(['<main', 'Compte commun'], false);
    }

    public function test_only_the_owner_says_whether_an_account_counts_as_available_cash(): void
    {
        // By default a current account counts and savings do not (docs/FINANCE.md R-20).
        $this->page($this->alice)
            ->set('new.name', 'Compte commun')->set('new.joint', true)->call('create')
            ->set('new.name', 'Livret')->set('new.type', 'savings')->call('create')->assertHasNoErrors()
            ->assertSee('hors liquidités disponibles');
        $this->actingAs($this->alice);
        $joint = Account::query()->where('name', 'Compte commun')->sole();
        $savings = Account::query()->where('name', 'Livret')->sole();
        $this->assertSame([true, false], [$joint->available, $savings->available]);

        // The owner changes it either way; the type alone changes nothing afterwards.
        $this->page($this->alice)->call('startEditing', $savings->id)->assertSet('edit.available', false)
            ->set('edit.available', true)->call('update')->assertHasNoErrors()->assertDontSee('hors liquidités disponibles');
        $this->assertTrue($savings->refresh()->available);
        $this->page($this->alice)->call('startEditing', $joint->id)->assertSet('edit.available', true)
            ->set('edit.available', false)->set('edit.type', 'checking')->call('update')->assertHasNoErrors();
        $this->assertFalse($joint->refresh()->available);
        $this->page($this->alice)->call('startEditing', $joint->id)->set('edit.type', 'savings')->call('update')->assertHasNoErrors();
        $this->assertSame([AccountType::Savings, false], [$joint->refresh()->type, $joint->available]);

        // A form that lost the box leaves the choice as it was.
        $this->page($this->alice)->call('startEditing', $savings->id)
            ->set('edit', ['name' => 'Livret', 'type' => 'savings', 'opening_balance' => '', 'opening_on' => ''])->call('update')->assertHasNoErrors();
        $this->assertTrue($savings->refresh()->available);

        // Another member sees the choice on the joint account and cannot change it.
        $this->page($this->bob)->assertSee('hors liquidités disponibles')
            ->call('startEditing', $joint->id)->assertForbidden();
        $this->page($this->bob)->set('editingId', $joint->id)->set('edit.name', 'Compte commun')->set('edit.available', true)->call('update')->assertForbidden();
        $this->assertFalse($joint->refresh()->available);
    }

    public function test_an_account_out_of_reach_answers_like_one_that_does_not_exist(): void
    {
        $private = Account::factory()->ownedBy($this->alice)->create(['name' => 'Livret secret']);
        $unknown = (string) Str::uuid();

        $this->page($this->bob)->assertDontSee('Livret secret');
        foreach (['startEditing', 'archive', 'unarchive', 'startReconciling'] as $action) {
            foreach ([$private->id, $unknown, 'not-an-identifier', '1'] as $identifier) {
                $this->page($this->bob)->call($action, $identifier)->assertNotFound();
            }
        }
        $this->page($this->bob)->set('editingId', $private->id)->set('edit.name', 'Vu')->call('update')->assertNotFound();
        $this->page($this->bob)->set('reconcilingId', $private->id)->set('reconciliation.on', '2026-02-01')->set('reconciliation.observed', '1')->call('compare')->assertNotFound();

        $this->assertSame('Livret secret', DB::table('accounts')->where('id', $private->id)->value('name'));
        $this->assertNull(DB::table('accounts')->where('id', $private->id)->value('archived_at'));
    }

    public function test_owner_and_sharing_never_change_after_creation(): void
    {
        $private = Account::factory()->ownedBy($this->alice)->create();

        foreach (['household_id' => $this->alice->household_id, 'owner_id' => $this->bob->id] as $column => $value) {
            try {
                $private->refresh()->forceFill([$column => $value])->save();
                $this->fail("An account changed its {$column}.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([$this->alice->id, null], array_values((array) DB::table('accounts')->where('id', $private->id)->first(['owner_id', 'household_id'])));
    }

    public function test_an_observed_balance_is_compared_and_the_gap_recorded_only_on_request(): void
    {
        $joint = Account::factory()->ownedBy($this->alice)->joint()->opening(100000, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->line($joint, -2500, '2026-01-10');
        $this->line($joint, 50000, '2026-01-15');
        $this->line($joint, -999, '2026-02-01');   // after the day compared: not in that balance

        // 1 000,00 - 25,00 + 500,00 = 1 475,00 computed on 31 January; the bank says 1 480,00.
        $page = $this->page($this->bob)->call('startReconciling', $joint->id)
            ->set('reconciliation.on', '2026-01-31')->set('reconciliation.observed', '1 480,00')
            ->call('compare')->assertHasNoErrors()
            ->assertSet('computed', 147500)->assertSet('gap', 500);
        $this->assertSame(3, DB::table('transactions')->count(), 'Comparing writes nothing.');

        // What is recorded is the gap the user has seen. If the form changed since the comparison,
        // or if the browser sends another gap, nothing is written and the real gap is shown.
        $page->set('reconciliation.reason', 'Frais non retrouvés')->set('reconciliation.observed', '2 000,00')
            ->call('adjust')->assertHasErrors('reconciliation.observed')->assertSet('gap', 52500);   // 2 000,00 - 1 475,00
        $page->set('reconciliation.observed', '1 480,00')->set('gap', 1)->call('adjust')->assertHasErrors('reconciliation.observed')->assertSet('gap', 500);
        $this->page($this->bob)->call('startReconciling', $joint->id)->set('reconciliation.on', '2026-01-31')->set('reconciliation.observed', '1 480,00')
            ->set('reconciliation.reason', 'Sans comparer')->call('adjust')->assertHasErrors('reconciliation.observed');
        $this->assertSame(3, DB::table('transactions')->count());

        // An adjustment needs a reason, and is a line of its own kind.
        $page->set('reconciliation.reason', '')->call('adjust')->assertHasErrors('reconciliation.reason');
        $this->assertSame(3, DB::table('transactions')->count());
        $page->set('reconciliation.reason', 'Frais non retrouvés')->call('adjust')->assertHasNoErrors();

        $adjustment = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('kind', TransactionKind::Adjustment)->sole();
        $this->assertSame([500, '2026-01-31', $joint->id], [$adjustment->amount_cents, $adjustment->booked_on->toDateString(), $adjustment->account_id]);
        $this->assertStringContainsString('Frais non retrouvés', $adjustment->label);
        $this->assertStringContainsString("1\u{202F}480,00", $adjustment->label);
        $this->assertSame(148000, $joint->balanceOn(CarbonImmutable::parse('2026-01-31')));
        // Traceable: who recorded it, and it is neither income nor expense.
        $this->assertSame([$this->bob->id, 'created'], array_values((array) DB::table('transaction_versions')->where('transaction_id', $adjustment->id)->first(['user_id', 'action'])));
        $this->actingAs($this->bob);
        $this->assertSame(
            ['income' => 50000, 'expense' => -2500, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 500],
            Flows::between(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31')),
        );

        // Now the account matches: nothing more to adjust. A lower observed balance gives a negative gap.
        $again = $this->page($this->alice)->call('startReconciling', $joint->id)
            ->set('reconciliation.on', '2026-01-31')->set('reconciliation.observed', '1480')
            ->call('compare')->assertSet('gap', 0)
            ->set('reconciliation.reason', 'Rien')->call('adjust')->assertHasErrors('reconciliation.observed');
        $again->set('reconciliation.observed', '1 470,10')->call('compare')->assertSet('gap', -990)
            ->set('reconciliation.reason', 'Chèque non saisi')->call('adjust')->assertHasNoErrors();
        $this->assertSame(5, DB::table('transactions')->count());
        $this->assertSame(147010, $joint->balanceOn(CarbonImmutable::parse('2026-01-31')));
        $this->assertSame(-490, Flows::between(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'))['adjustments']);   // +5,00 - 9,90
    }

    public function test_changing_the_opening_balance_recomputes_the_balance(): void
    {
        $account = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create();
        $this->line($account, -1000, '2026-01-05');
        $this->line($account, -2000, '2026-01-10');
        $this->line($account, -4000, '2026-01-20');
        $balance = fn (string $on) => $account->refresh()->balanceOn(CarbonImmutable::parse($on));
        $this->assertSame(93000, $balance('2026-12-31'));   // 1 000,00 - 10,00 - 20,00 - 40,00

        // 500,00 at the end of 10 January: the lines of that day and before are history, no longer counted.
        $this->page($this->alice)->call('startEditing', $account->id)
            ->set('edit.opening_balance', '500,00')->set('edit.opening_on', '2026-01-10')->call('update')->assertHasNoErrors();
        $this->assertSame([null, 50000, 46000], [$balance('2026-01-09'), $balance('2026-01-10'), $balance('2026-12-31')]);

        // Without an opening balance, the balance is unknown, not zero.
        $this->page($this->alice)->call('startEditing', $account->id)
            ->set('edit.opening_balance', '')->set('edit.opening_on', '')->call('update')->assertHasNoErrors();
        $this->assertNull($balance('2026-12-31'));
        $this->assertSame(3, DB::table('transactions')->count(), 'No line was touched.');
    }

    public function test_a_balance_cannot_be_compared_where_it_is_unknown(): void
    {
        $dated = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create();
        $undated = Account::factory()->ownedBy($this->alice)->opening(null, null)->create();
        $archived = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create();
        $archived->forceFill(['archived_at' => now()])->save();

        // On or before the opening date, the opening balance itself is what should be corrected.
        // And nobody observes a balance on a day that has not come yet.
        foreach ([[$dated, '2026-01-01'], [$dated, '2025-12-31'], [$undated, '2026-02-01'], [$dated, now()->addDay()->toDateString()], [$dated, '0000-01-01']] as [$account, $on]) {
            $this->page($this->alice)->call('startReconciling', $account->id)
                ->set('reconciliation.on', $on)->set('reconciliation.observed', '900,00')->set('reconciliation.reason', 'Essai')
                ->call('compare')->assertHasErrors('reconciliation.on')
                ->call('adjust')->assertHasErrors('reconciliation.on');
        }
        $this->page($this->alice)->call('startReconciling', $dated->id)
            ->set('reconciliation.on', '2026-02-01')->set('reconciliation.observed', 'mille')->call('compare')->assertHasErrors('reconciliation.observed');
        // An archived account takes no new line, adjustments included.
        $this->page($this->alice)->call('startReconciling', $archived->id)->assertNotFound();

        $this->assertSame(0, DB::table('transactions')->count());
    }
}
