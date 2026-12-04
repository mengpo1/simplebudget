<?php

namespace Tests\Feature\Exports;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Livewire\Dashboard;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * REQ-24, R-10, R-20, INV-01: the totals a person works out again from an exported file are those of their
 * dashboard for the same period, to the cent, and each reader gets the nature their own accounts give a line.
 * Every expected sum below was added up by hand from the amounts written in the test: none is read from the
 * code under test.
 */
class ExportTotalsTest extends TestCase
{
    use ReadsExports, RefreshDatabase;

    private const MARCH = ['du' => '2026-03-01', 'au' => '2026-03-31'];

    private function line(Account $account, string $on, int $cents, string $label): Transaction
    {
        return Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    /**
     * The amounts of a CSV file added up by nature, in cents, read from the text of the file alone.
     *
     * @return array<string, int>
     */
    private function csvSums(string $csv): array
    {
        $sums = [];
        $rows = array_filter(explode("\r\n", substr($csv, 3))); // after the byte order mark
        array_shift($rows);
        foreach ($rows as $row) {
            $cells = str_getcsv($row, ';', '"', '');
            $sums[$cells[9]] = ($sums[$cells[9]] ?? 0) + (int) str_replace(',', '', $cells[5]);
        }
        ksort($sums);

        return $sums;
    }

    /**
     * The same from a JSON file.
     *
     * @return array<string, int>
     */
    private function jsonSums(string $json): array
    {
        $sums = [];
        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR)['transactions'] as $line) {
            $this->assertIsInt($line['amount_cents']);
            $sums[$line['nature']] = ($sums[$line['nature']] ?? 0) + $line['amount_cents'];
        }
        ksort($sums);

        return $sums;
    }

    /** @return array<string, int> */
    private function dashboardTotals(User $reader): array
    {
        $totals = Livewire::actingAs($reader->refresh())
            ->withQueryParams(['periode' => 'custom'] + self::MARCH)
            ->test(Dashboard::class)
            ->viewData('totals');

        return array_intersect_key($totals, array_flip(['income', 'expense', 'funds_in', 'funds_out', 'adjustments', 'flow_balance']));
    }

    public function test_the_sums_of_a_file_by_nature_are_the_totals_of_the_dashboard_for_each_reader(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        $home = Household::factory()->create();
        $alice = User::factory()->inHousehold($home)->create();
        $bob = User::factory()->inHousehold($home)->create();
        $this->actingAs($alice);
        $current = Account::factory()->ownedBy($alice)->opening(0, '2025-12-31')->create(['name' => 'Courant Alice']);
        $savings = Account::factory()->ownedBy($alice)->opening(0, '2025-12-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $joint = Account::factory()->ownedBy($bob)->joint()->opening(0, '2025-12-31')->create(['name' => 'Compte joint']);
        $bobCurrent = Account::factory()->ownedBy($bob)->opening(0, '2025-12-31')->create(['name' => 'Courant Bob']);
        $groceries = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $home->id)->where('code', 'food.groceries')->sole();

        $this->line($current, '2026-03-02', 250000, 'Salaire EXEMPLE');
        $this->line($current, '2026-03-03', -70000, 'Loyer EXEMPLE')->markFixed(true);
        $this->line($current, '2026-03-05', -4210, 'Courses EXEMPLE')->categorise($groceries);
        $this->line($current, '2026-03-06', -5, '-Petit achat');
        $this->line($current, '2026-03-07', 2000, 'Avoir magasin EXEMPLE')->categorise($groceries);
        $this->line($current, '2026-03-08', 0, 'Ligne nulle');
        Transfer::between($current, $savings, 30000, CarbonImmutable::parse('2026-03-10'), 'Vers livret');
        Transfer::between($current, $joint, 80000, CarbonImmutable::parse('2026-03-11'), 'Vers joint');
        Transfer::ofSingleLeg($this->line($current, '2026-03-12', -15000, 'Vers ailleurs'), true);
        $adjustment = new Transaction(['amount_cents' => 777, 'booked_on' => '2026-03-20', 'label' => 'Ecart constate']);
        $adjustment->account_id = $current->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $this->line($current, '2026-03-23', -900, 'Ligne retiree')->delete();
        $this->line($current, '2026-04-02', -1, 'Hors periode');
        $this->actingAs($bob->refresh());
        $this->line($bobCurrent, '2026-03-14', -999, 'Prive de Bob');
        $this->line($joint, '2026-03-15', -3000, 'Courses communes');

        // Alice sees her two accounts and the joint one. By hand:
        //   expenses  -70000 - 4210 - 5 - 3000 = -77215, and the credit note of +2000 comes off them: -75215
        //   transfers -30000 + 30000 - 80000 + 80000 = 0: both ends of each are hers to see
        //   flow balance 250000 - 75215 - 15000 = 159785 (an adjustment is no flow)
        $this->assertSame([
            'Ajustement' => 777,
            'Dépense' => -77215,
            'Montant nul' => 0,
            'Remboursement' => 2000,
            'Revenu' => 250000,
            'Sortie de fonds' => -15000,
            'Virement interne' => 0,
        ], $this->csvSums($this->csvFile($alice, self::MARCH)));
        $this->assertSame([
            'adjustment' => 777,
            'expense' => -75215,
            'funds_out' => -15000,
            'income' => 250000,
            'internal_transfer' => 0,
            'nil' => 0,
        ], $this->jsonSums($this->jsonFile($alice, self::MARCH)));
        $this->assertSame([
            'income' => 250000,
            'expense' => -75215,
            'funds_in' => 0,
            'funds_out' => -15000,
            'adjustments' => 777,
            'flow_balance' => 159785,
        ], $this->dashboardTotals($alice));

        // Bob sees his own account and the joint one, not the account the 800.00 came from: funds coming in.
        // By hand: expenses -999 - 3000 = -3999; flow balance 80000 - 3999 = 76001.
        $this->assertSame(['Dépense' => -3999, 'Entrée de fonds' => 80000], $this->csvSums($this->csvFile($bob, self::MARCH)));
        $this->assertSame(['expense' => -3999, 'funds_in' => 80000], $this->jsonSums($this->jsonFile($bob, self::MARCH)));
        $this->assertSame([
            'income' => 0,
            'expense' => -3999,
            'funds_in' => 80000,
            'funds_out' => 0,
            'adjustments' => 0,
            'flow_balance' => 76001,
        ], $this->dashboardTotals($bob));
    }
}
