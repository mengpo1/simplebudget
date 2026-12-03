<?php

namespace Tests\Feature\Wealth;

use App\Enums\AccountType;
use App\Enums\AssetType;
use App\Livewire\Admin\Users;
use App\Livewire\Wealth;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Household;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Wealth\NetWorth;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What the tests of the wealth share (REQ-21, AD-024): a synthetic household read on Monday 15 June
 * 2026 — Alice and Bob —, Carol of another household, and an administrator who belongs to none.
 * Every name and amount is made up; every expected figure is worked out by hand from this table,
 * in cents, apart from the code under test.
 *
 * Accounts, all known at the end of 2025:
 * - « Courant Alice », private: 2 000,00; + 2 500,00 on 28 January; − 500,00 on the 10th of each
 *   month from February to June (the instalments of her car loan); − 300,00 moved to her savings
 *   on 2 March. 4 500,00 at the end of January, 4 000,00 of February, 3 200,00 of March, 2 700,00
 *   of April, 2 200,00 of May, 1 700,00 on 15 June.
 * - « Livret Alice », private savings: 5 000,00; + 75,00 of interest on 5 January; + 300,00 received
 *   on 2 March; − 200,00 withdrawn on 20 May. 5 075,00 at the end of January and February, 5 375,00
 *   of March and April, 5 175,00 since 20 May.
 * - « Compte commun », joint: 3 000,00; − 856,07 on 5 February, 5 March and 5 April (the instalments
 *   of the mortgage). 2 143,93 at the end of February, 1 287,86 of March, 431,79 since 5 April.
 * - « Courant Bob », private: 1 234,56. « Courant Carol », private, another household: 9 999,99.
 *
 * Assets that are no bank account:
 * - « PEA exemple », Alice's own, securities, followed from 1 January 2026: 10 000,00 on 31 January,
 *   10 600,00 on 30 April.
 * - « Maison exemple », common to the household, real estate, followed from 1 January 2026:
 *   250 000,00 on 1 January, 255 000,00 on 31 May.
 * - « Assurance-vie de Bob », Bob's own, life insurance, followed from 15 January 2026: 7 777,77
 *   on 15 January.
 *
 * Loans:
 * - « Prêt immobilier commun », on the joint account: 10 000,00 borrowed on 5 January 2026 at 5 % a
 *   year, 12 monthly instalments of 856,07 from 5 February (the loan of Tests\Feature\Loans\LoanCase,
 *   whose schedule was worked out apart: 814,40, 817,80, 821,20 then 824,63 of principal). Its
 *   first three instalments are paid: 10 000,00 left until 4 February, 9 185,60 from 5 February,
 *   8 367,80 from 5 March, 7 546,60 from 5 April — by the payments, an estimate, the instalments of
 *   5 May and 5 June waiting.
 * - « Prêt auto », on Alice's current account: 6 000,00 borrowed on 10 January 2026 without interest,
 *   12 monthly instalments of 500,00 from 10 February, the five due all paid. Its lender said
 *   4 550,00 were left at the end of 30 April — 50,00 more than the payments say. 6 000,00 until
 *   9 February, 5 500,00 from 10 February, 5 000,00 from 10 March, 4 500,00 from 10 April by the
 *   payments; 4 550,00 observed on 30 April; 4 050,00 from 10 May and 3 550,00 from 10 June, updated.
 *
 * On 15 June 2026, what Alice sees: 2 131,79 on current accounts, 5 175,00 of savings, 10 600,00 of
 * securities, 255 000,00 of real estate — 272 906,79 owned; 7 546,60 + 3 550,00 = 11 096,60 owed;
 * 261 810,19 net.
 */
abstract class WealthCase extends TestCase
{
    use RefreshDatabase;

    protected Household $household;

    protected User $alice;

    protected User $bob;

    protected User $carol;

    protected User $admin;

    protected Account $courant;

    protected Account $livret;

    protected Account $joint;

    protected Account $bobCourant;

    protected Account $carolCourant;

    protected Asset $pea;

    protected Asset $maison;

    protected Asset $bobVie;

    protected Loan $immo;

    protected Loan $auto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create(['name' => 'Foyer Martin']);
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create(['name' => 'Foyer Durand']))->create(['name' => 'Carol Durand']);
        $this->admin = User::factory()->admin()->create(['name' => 'Dana Admin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(200000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(500000, '2025-12-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(300000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->bobCourant = Account::factory()->ownedBy($this->bob)->opening(123456, '2025-12-31')->create(['name' => 'Courant Bob']);
        $this->carolCourant = Account::factory()->ownedBy($this->carol)->opening(999999, '2025-12-31')->create(['name' => 'Courant Carol']);

        $this->actingAs($this->alice);
        $this->line($this->courant, '2026-01-28', 250000, 'Opa');
        $this->line($this->livret, '2026-01-05', 7500, 'Opb')->categorise($this->common('assets.interest'));
        Transfer::between($this->courant, $this->livret, 30000, CarbonImmutable::parse('2026-03-02'), 'Opc');
        $this->line($this->livret, '2026-05-20', -20000, 'Opd');

        $this->immo = Loan::open($this->joint, $this->terms(['name' => 'Prêt immobilier commun']));
        foreach ([1 => '2026-02-05', 2 => '2026-03-05', 3 => '2026-04-05'] as $number => $on) {
            $this->immo->match($this->instalment($this->immo, $number), $this->line($this->joint, $on, -85607, 'Ope'));
        }
        $this->auto = Loan::open($this->courant, $this->terms(['name' => 'Prêt auto', 'principal_cents' => 600000, 'started_on' => '2026-01-10', 'rate_milli_percent' => 0, 'first_due_on' => '2026-02-10']));
        foreach ([1 => '2026-02-10', 2 => '2026-03-10', 3 => '2026-04-10', 4 => '2026-05-10', 5 => '2026-06-10'] as $number => $on) {
            $this->auto->match($this->instalment($this->auto, $number), $this->line($this->courant, $on, -50000, 'Opf'));
        }
        $this->auto->addObservation(CarbonImmutable::parse('2026-04-30'), 455000);

        $this->pea = $this->asset('PEA exemple', AssetType::Securities, '2026-01-01', false, ['2026-01-31' => 1000000, '2026-04-30' => 1060000]);
        $this->maison = $this->asset('Maison exemple', AssetType::RealEstate, '2026-01-01', true, ['2026-01-01' => 25000000, '2026-05-31' => 25500000]);
        $this->actingAs($this->bob);
        $this->bobVie = $this->asset('Assurance-vie de Bob', AssetType::LifeInsurance, '2026-01-15', false, ['2026-01-15' => 777777]);
        $this->actingAs($this->alice);
    }

    /**
     * The terms of a loan: 10 000,00 at 5 % a year over 12 months from 5 February 2026, with what a test changes of them.
     *
     * @param  array<string, mixed>  $changes
     * @return array{name: string, lender: ?string, principal_cents: int, started_on: string, rate_milli_percent: int, instalments: int, frequency: string, payment_cents: ?int, insurance_cents: int, fees_cents: int, first_due_on: string, followed_from: ?string}
     */
    protected function terms(array $changes = []): array
    {
        return $changes + [
            'name' => 'Prêt', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0,
            'first_due_on' => '2026-02-05', 'followed_from' => null,
        ];
    }

    /** A line written by the current user, with a made-up label the dictionary does not know. */
    protected function line(Account $account, string $on, int $cents, string $label = 'Opz'): Transaction
    {
        return Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    /** A common category of the household, by its code in the initial nomenclature. */
    protected function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** An instalment by its number, whoever may see it. */
    protected function instalment(Loan $loan, int $number): LoanInstalment
    {
        return LoanInstalment::withoutGlobalScope(VisibleToCurrentUser::class)->where('loan_id', $loan->id)->where('number', $number)->sole();
    }

    /**
     * An asset entered by the current user, with its valuations.
     *
     * @param  array<string, int>  $valuations  day => cents
     */
    protected function asset(string $name, AssetType $type, string $from, bool $common, array $valuations = []): Asset
    {
        $asset = Asset::open($name, $type, CarbonImmutable::parse($from), $common);
        foreach ($valuations as $on => $cents) {
            $asset->addValuation(CarbonImmutable::parse($on), $cents);
        }

        return $asset;
    }

    /**
     * The wealth of a perimeter as a person reads it, at the end of a day — today unless one is given.
     *
     * @return array<string, mixed>
     */
    protected function wealth(User $reader, string $scope = 'accessible', ?string $on = null): array
    {
        $this->actingAs($reader);

        return NetWorth::on(NetWorth::read($scope, CarbonImmutable::today()), $on === null ? CarbonImmutable::today() : CarbonImmutable::parse($on));
    }

    /**
     * The three sums of a wealth and whether it is complete.
     *
     * @param  array<string, mixed>  $state
     * @return array{int, int, int, bool}
     */
    protected function sums(array $state): array
    {
        return [$state['gross'], $state['debts'], $state['net'], $state['complete']];
    }

    /**
     * What a wealth is made of: each class that holds something, with the name and the amount of each element.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, array<string, int>>
     */
    protected function made(array $state): array
    {
        $made = [];
        foreach ([...$state['assets'], ...$state['liabilities']] as $class => $held) {
            if ($held['items'] !== []) {
                $made[$class] = array_column($held['items'], 'cents', 'name');
            }
        }

        return $made;
    }

    /**
     * What is missing of a wealth, by name.
     *
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    protected function missing(array $state): array
    {
        return array_column($state['missing'], 'name');
    }

    /**
     * What the history of an asset says, in order, with who decided.
     *
     * @return list<string>
     */
    protected function history(Asset $asset): array
    {
        return array_map(fn (array $entry) => $entry['action'].' — '.$entry['name'], Asset::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($asset->id)->history);
    }

    /**
     * The register as the database holds it, lines and versions: to see that nothing of the wealth
     * ever writes, changes or removes a line.
     */
    protected function register(): string
    {
        return DB::table('transactions')->orderBy('id')->get()->toJson().DB::table('transaction_versions')->orderBy('id')->get()->toJson();
    }

    /** Everything the database holds of assets and of their valuations. */
    protected function stored(): string
    {
        return DB::table('assets')->orderBy('id')->get()->toJson().DB::table('asset_valuations')->orderBy('id')->get()->toJson();
    }

    /** The refusal of what the rules do not allow; the test fails if it is accepted. */
    protected function refusal(callable $write): string
    {
        try {
            $write();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('What the rules of the assets refuse was accepted.');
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
        return Livewire::actingAs($user)->withQueryParams($query)->test(Wealth::class);
    }

    /**
     * The administrator moves a person into a household, or out of any, from the administration page.
     */
    protected function move(User $user, ?Household $to): void
    {
        Livewire::actingAs($this->admin)->test(Users::class)->call('assignHousehold', $user->id, $to === null ? '' : (string) $to->id)->assertHasNoErrors();
        $user->refresh();
    }
}
