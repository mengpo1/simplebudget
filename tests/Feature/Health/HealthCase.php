<?php

namespace Tests\Feature\Health;

use App\Finance\Period;
use App\Health\Coverage;
use App\Livewire\Health;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Reimbursement;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What the tests of the health follow-up share (REQ-19, AD-022): a synthetic household read on
 * Monday 15 June 2026 — Alice and Bob, with two private accounts for Alice, one for Bob and two
 * joint accounts —, Carol of another household, and an administrator who belongs to none.
 *
 * Labels are made up. Those of expenses hold a word the local dictionary knows (a pharmacy, a
 * doctor): such a line is classified as health when it is written, as it would be after an import.
 * A sum received is classified by nobody: until a person says it is a refund, it counts as income.
 */
abstract class HealthCase extends TestCase
{
    use RefreshDatabase;

    protected Household $household;

    protected User $alice;

    protected User $bob;

    protected User $carol;

    protected User $admin;

    protected Account $courant;

    protected Account $second;

    protected Account $joint;

    protected Account $jointBis;

    protected Account $bobCourant;

    protected Account $carolCourant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create(['name' => 'Carol Durand']);
        $this->admin = User::factory()->admin()->create(['name' => 'Dana Admin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->second = Account::factory()->ownedBy($this->alice)->opening(0, '2025-12-31')->create(['name' => 'Second compte Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(50000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->jointBis = Account::factory()->ownedBy($this->bob)->joint()->opening(0, '2025-12-31')->create(['name' => 'Commun bis']);
        $this->bobCourant = Account::factory()->ownedBy($this->bob)->opening(0, '2025-12-31')->create(['name' => 'Courant Bob']);
        $this->carolCourant = Account::factory()->ownedBy($this->carol)->opening(0, '2025-12-31')->create(['name' => 'Courant Carol']);
        $this->actingAs($this->alice);
    }

    /** A common category of the household, by its code in the initial nomenclature. */
    protected function category(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** A line written by the current user; classified by hand when a code is given, left to the rules otherwise. */
    protected function line(Account $account, string $on, int $cents, string $label, ?string $code = null): Transaction
    {
        $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        if ($code !== null) {
            $line->categorise($this->category($code));
        }

        return $line;
    }

    /**
     * What the current user reads of the medical expenses of 2026.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    protected function coverage(?Period $period = null): array
    {
        return Coverage::of($period ?? Period::year(2026));
    }

    /**
     * What the current user reads of one expense: paid, refunded, left to pay, excess and state.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: string}|null nothing when the expense is none of theirs, or no medical expense
     */
    protected function read(Transaction $expense): ?array
    {
        $row = collect($this->coverage()['rows'])->first(fn (array $row) => $row['line']->id === $expense->id);

        return $row === null ? null : [$row['paid'], $row['refunded'], $row['remaining'], $row['excess'], $row['state']];
    }

    /**
     * The refunds that wait for the current user, by label: what is left of each.
     *
     * @return array<string, int>
     */
    protected function waiting(): array
    {
        return collect(Coverage::refunds())->mapWithKeys(fn (array $row) => [$row['line']->label => $row['available']])->all();
    }

    /** The relation that holds between two lines, whoever may see it. */
    protected function relation(Transaction $expense, Transaction $refund): Reimbursement
    {
        return Reimbursement::withoutGlobalScope(VisibleToCurrentUser::class)->where('expense_id', $expense->id)->where('refund_id', $refund->id)->whereNull('undone_at')->sole();
    }

    /** The refusal of what the rules do not allow; the test fails if it is accepted. */
    protected function refusal(callable $write): string
    {
        try {
            $write();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('What the rules of the health follow-up refuse was accepted.');
    }

    /** An amount as the pages print it: "1 234,56 €". */
    protected function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /**
     * @param  array<string, string>  $query
     */
    protected function page(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Health::class);
    }
}
