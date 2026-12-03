<?php

namespace Tests\Feature\Households;

use App\Finance\Flows;
use App\Livewire\Admin\Users;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What the tests of a change of household share (AD-024, A1 to A4): a synthetic household of three —
 * Alice, who holds the joint account; Chloé, who holds the joint savings; Bob, who leaves —, Carol
 * of another household, and an administrator who belongs to none and moves people as the
 * administration page does. Read on 15 June 2026; every amount is written by hand, in cents.
 */
abstract class HouseholdCase extends TestCase
{
    use RefreshDatabase;

    protected Household $martin;

    protected Household $durand;

    protected User $alice;

    protected User $bob;

    protected User $chloe;

    protected User $carol;

    protected User $admin;

    protected Account $joint;

    protected Account $jointSavings;

    protected Account $aliceCourant;

    protected Account $bobCourant;

    protected Account $bobLivret;

    protected Account $durandJoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->martin = Household::factory()->create(['name' => 'Foyer Martin']);
        $this->durand = Household::factory()->create(['name' => 'Foyer Durand']);
        $this->alice = User::factory()->inHousehold($this->martin)->create(['name' => 'Alice Martin', 'username' => 'alice']);
        $this->bob = User::factory()->inHousehold($this->martin)->create(['name' => 'Bob Martin', 'username' => 'bob']);
        $this->chloe = User::factory()->inHousehold($this->martin)->create(['name' => 'Chloé Martin', 'username' => 'chloe']);
        $this->carol = User::factory()->inHousehold($this->durand)->create(['name' => 'Carol Durand', 'username' => 'carol']);
        $this->admin = User::factory()->admin()->create(['name' => 'Dana Admin', 'username' => 'admin']);

        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(100000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->jointSavings = Account::factory()->ownedBy($this->chloe)->joint()->opening(0, '2025-12-31')->create(['name' => 'Épargne commune']);
        $this->aliceCourant = Account::factory()->ownedBy($this->alice)->opening(0, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->bobCourant = Account::factory()->ownedBy($this->bob)->opening(200000, '2025-12-31')->create(['name' => 'Courant Bob']);
        $this->bobLivret = Account::factory()->ownedBy($this->bob)->opening(0, '2025-12-31')->create(['name' => 'Livret Bob']);
        $this->durandJoint = Account::factory()->ownedBy($this->carol)->joint()->opening(0, '2025-12-31')->create(['name' => 'Commun Durand']);
    }

    /**
     * The administrator moves a person into a household, or out of any, from the administration page.
     */
    protected function move(User $user, ?Household $to): Testable
    {
        $page = Livewire::actingAs($this->admin)->test(Users::class)->call('assignHousehold', $user->id, $to === null ? '' : (string) $to->id);
        $user->refresh();

        return $page;
    }

    /** Signs a person in as the database knows them now. */
    protected function signIn(User $user): User
    {
        $this->actingAs($user->refresh());

        return $user;
    }

    protected function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    /** A line written by a person; classified by hand when a category is given, left to the rules otherwise. */
    protected function line(User $author, Account $account, string $on, int $cents, string $label, ?Category $category = null): Transaction
    {
        $this->signIn($author);
        $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        if ($category !== null) {
            $line->categorise($category);
        }

        return $line;
    }

    /** A common category of a household — the one that is left by default — by its code in the initial nomenclature. */
    protected function common(string $code, ?Household $household = null): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', ($household ?? $this->martin)->id)->where('code', $code)->sole();
    }

    /** A private category of a person, by its code in the initial nomenclature. */
    protected function own(User $user, string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('user_id', $user->id)->where('code', $code)->sole();
    }

    /** A category a household made for itself: no entry of the nomenclature, hence no code. */
    protected function custom(Household $household, string $name, ?Category $parent = null, string $kind = 'expense'): Category
    {
        $id = (new Category)->newUniqueId();
        DB::table('categories')->insert([
            'id' => $id, 'household_id' => $household->id, 'parent_id' => $parent?->id, 'kind' => $kind, 'name' => $name,
            'created_at' => '2026-01-02 10:00:00', 'updated_at' => '2026-01-02 10:00:00',
        ]);

        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($id);
    }

    /**
     * Rows of a table exactly as the database holds them, in the order of their identifiers.
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $table, ?callable $only = null): array
    {
        return DB::table($table)->when($only !== null, $only)->orderBy($table === 'health_followups' ? 'transaction_id' : 'id')->get()->map(fn (object $row) => (array) $row)->all();
    }

    /**
     * What entered and left the accounts a person sees in 2026.
     *
     * @return array{income: int, expense: int, funds_in: int, funds_out: int, adjustments: int}
     */
    protected function flowsSeenBy(User $reader): array
    {
        $this->signIn($reader);

        return Flows::between($this->day('2026-01-01'), $this->day('2026-12-31'));
    }

    /**
     * @return array{income: int, expense: int, funds_in: int, funds_out: int, adjustments: int}
     */
    protected function flows(int $income = 0, int $expense = 0, int $fundsIn = 0, int $fundsOut = 0): array
    {
        return ['income' => $income, 'expense' => $expense, 'funds_in' => $fundsIn, 'funds_out' => $fundsOut, 'adjustments' => 0];
    }

    /** The refusal of what the rules do not allow; the test fails if it is accepted. */
    protected function refusal(callable $write): string
    {
        try {
            $write();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('What the rules refuse was accepted.');
    }
}
