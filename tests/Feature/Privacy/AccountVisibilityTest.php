<?php

namespace Tests\Feature\Privacy;

use App\Finance\Flows;
use App\Models\Account;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * INV-18, DF-016: a private account is invisible to everybody but its owner, including through
 * transactions, totals, transfers and the administrator role. INV-09: a joint account is one account.
 */
class AccountVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private User $carol;

    private User $admin;

    private Account $alicePrivate;

    private Account $bobPrivate;

    private Account $joint;

    private Account $carolPrivate;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create();
        $this->bob = User::factory()->inHousehold($household)->create();
        $this->carol = User::factory()->create();                 // no household
        $this->admin = User::factory()->admin()->create();        // administrator, no household

        $this->alicePrivate = Account::factory()->ownedBy($this->alice)->create(['name' => 'Alice privé']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->create(['name' => 'Bob privé']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->create(['name' => 'Compte joint']);
        $this->carolPrivate = Account::factory()->ownedBy($this->carol)->create(['name' => 'Carol privé']);

        foreach ([[$this->alicePrivate, -1000], [$this->bobPrivate, -2000], [$this->joint, -4000], [$this->carolPrivate, -8000]] as [$account, $cents]) {
            Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => '2026-02-01']);
        }
    }

    /**
     * @return list<string>
     */
    private function accountNamesSeenBy(?User $user): array
    {
        $user === null ? Auth::logout() : $this->actingAs($user);

        return Account::query()->orderBy('name')->pluck('name')->all();
    }

    public function test_each_user_sees_only_own_accounts_and_the_joint_accounts_of_their_household(): void
    {
        $this->assertSame(['Alice privé', 'Compte joint'], $this->accountNamesSeenBy($this->alice));
        $this->assertSame(['Bob privé', 'Compte joint'], $this->accountNamesSeenBy($this->bob));
        $this->assertSame(['Carol privé'], $this->accountNamesSeenBy($this->carol));
    }

    public function test_the_administrator_role_gives_no_access_to_finances(): void
    {
        $this->assertSame([], $this->accountNamesSeenBy($this->admin));
        $this->assertSame(0, Transaction::query()->count());
        $this->assertFalse(Gate::forUser($this->admin)->allows('view', $this->alicePrivate));
        $this->assertFalse(Gate::forUser($this->admin)->allows('view', $this->joint));
    }

    public function test_nothing_is_visible_without_an_authenticated_user(): void
    {
        $this->assertSame([], $this->accountNamesSeenBy(null));
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Transfer::query()->count());
    }

    public function test_a_private_account_of_another_member_does_not_exist_for_me(): void
    {
        $this->actingAs($this->alice);

        $this->assertNull(Account::query()->find($this->bobPrivate->id));
        $this->assertSame(0, Account::query()->where('name', 'like', 'Bob%')->count(), 'Search reveals nothing.');
        $this->assertSame(0, Transaction::query()->where('account_id', $this->bobPrivate->id)->count());
        $this->assertSame([-4000, -1000], Transaction::query()->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertFalse(Gate::forUser($this->alice)->allows('view', $this->bobPrivate));
        $this->assertFalse(Gate::forUser($this->alice)->allows('update', $this->bobPrivate));
    }

    public function test_totals_never_include_what_the_user_cannot_see(): void
    {
        $year = [CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')];

        $expenseOf = fn (int $cents) => ['income' => 0, 'expense' => $cents, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0];

        $this->actingAs($this->alice);
        $this->assertSame($expenseOf(-5000), Flows::between(...$year));   // own -10,00 + joint -40,00
        $this->actingAs($this->bob);
        $this->assertSame($expenseOf(-6000), Flows::between(...$year));   // own -20,00 + joint -40,00
        $this->actingAs($this->carol);
        $this->assertSame($expenseOf(-8000), Flows::between(...$year));
        $this->actingAs($this->admin);
        $this->assertSame($expenseOf(0), Flows::between(...$year));

        // Naming an account one cannot see adds nothing: a perimeter never exceeds what its reader sees.
        $everyAccount = [$this->alicePrivate, $this->bobPrivate, $this->joint, $this->carolPrivate];
        $this->assertSame($expenseOf(0), Flows::between(...[...$year, $everyAccount]));
        $this->actingAs($this->bob);
        $this->assertSame($expenseOf(-6000), Flows::between(...[...$year, $everyAccount]));
        $this->assertSame($expenseOf(0), Flows::between(...[...$year, [$this->alicePrivate, $this->carolPrivate]]));
        Auth::logout();
        $this->assertSame($expenseOf(0), Flows::between(...[...$year, $everyAccount]));
    }

    public function test_a_joint_account_is_one_account_shared_by_the_household(): void
    {
        $this->actingAs($this->bob);
        $seenByBob = Account::query()->findOrFail($this->joint->id);

        $this->assertTrue($seenByBob->isJoint());
        $this->assertTrue(Gate::forUser($this->bob)->allows('update', $seenByBob), 'A member may record transactions.');
        $this->assertFalse(Gate::forUser($this->bob)->allows('manage', $seenByBob), 'Only the owner changes or archives the account.');
        $this->assertFalse(Gate::forUser($this->carol)->allows('view', $this->joint));

        // Counted once for the household: the accounts visible to Alice or Bob contain it a single time.
        $this->actingAs($this->alice);
        $ids = Account::query()->pluck('id');
        $this->actingAs($this->bob);
        $ids = $ids->merge(Account::query()->pluck('id'))->unique();
        $this->assertCount(3, $ids);
    }

    public function test_a_joint_account_must_belong_to_the_household_of_its_owner(): void
    {
        $otherHousehold = Household::factory()->create();

        $this->expectException(DomainException::class);
        Account::factory()->ownedBy($this->alice)->create(['household_id' => $otherHousehold->id]);
    }

    public function test_the_other_side_of_a_transfer_stays_invisible(): void
    {
        $this->actingAs($this->alice);
        $transfer = Transfer::between($this->alicePrivate, $this->joint, 15000, CarbonImmutable::parse('2026-02-05'), 'Alimentation du compte joint');

        // Bob sees the line on the joint account, and nothing that reveals where the money came from:
        // neither the other line, nor the transfer itself. (Tests\Feature\Privacy\TransferPrivacyTest
        // checks every answer he can get about it.)
        $this->actingAs($this->bob);
        $this->assertSame([-4000, 15000], Transaction::query()->where('account_id', $this->joint->id)->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame(0, Transaction::query()->where('account_id', $this->alicePrivate->id)->count());
        $this->assertNull(Transfer::query()->find($transfer->id));
        $this->assertSame(0, Transfer::query()->count());

        // Carol and the administrator see nothing of it at all.
        foreach ([$this->carol, $this->admin] as $outsider) {
            $this->actingAs($outsider);
            $this->assertSame(0, Transaction::query()->whereIn('amount_cents', [15000, -15000])->count());
            $this->assertSame(0, Transfer::query()->count());
        }

        $this->assertSame(2, Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transfer_id', $transfer->id)->count());
    }
}
