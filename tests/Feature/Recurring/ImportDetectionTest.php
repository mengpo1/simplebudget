<?php

namespace Tests\Feature\Recurring;

use App\Imports\CsvProfile;
use App\Livewire\Alerts;
use App\Livewire\Recurrences;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Household;
use App\Models\Import;
use App\Models\Recurrence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Statements imported, imported again and cancelled, and what is worked out from the register after
 * each (docs/FINANCE.md R-26, R-27): an import marks its account as due, the pages work it out when
 * they open, no recurring expense and no alert ever comes twice, and what a person decided outlives
 * the lines. Synthetic statements, read on 15 June 2026.
 */
class ImportDetectionTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private Account $checking;

    /** March to May: a subscription at 13,49 and a bill that is never the same. */
    private const SPRING = [
        ['05/03/2026', 'PRLV SEPA STREAMFLIX', '-13,49'],
        ['12/03/2026', 'PRLV SEPA ELECTRA ENERGIE', '-61,37'],
        ['06/04/2026', 'PRLV SEPA STREAMFLIX', '-13,49'],
        ['13/04/2026', 'PRLV SEPA ELECTRA ENERGIE', '-84,20'],
        ['05/05/2026', 'PRLV SEPA STREAMFLIX', '-13,49'],
        ['12/05/2026', 'PRLV SEPA ELECTRA ENERGIE', '-55,10'],
        ['28/05/2026', 'VIR SEPA EMPLOYEUR EXEMPLE', '2 500,00'],
    ];

    /** The next statement starts where the first ended — it gives the 5th of May again — and the subscription costs 14,99. */
    private const JUNE = [
        ['05/05/2026', 'PRLV SEPA STREAMFLIX', '-13,49'],
        ['05/06/2026', 'PRLV SEPA STREAMFLIX', '-14,99'],
        ['12/06/2026', 'PRLV SEPA ELECTRA ENERGIE', '-70,90'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        $this->alice = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-02-28')->create();
        $this->actingAs($this->alice);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $operations  date, label, amount
     */
    private function import(array $operations, string $name): Import
    {
        $lines = ['Date;Libellé;Montant'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', $operation);
        }
        $import = Import::start($this->checking, $name, implode("\r\n", $lines)."\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: null, referenceIsUnique: false,
        ));
        $import->confirm();

        return $import;
    }

    private function due(): bool
    {
        return DB::table('accounts')->where('id', $this->checking->id)->value('detected_on') === null;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: int}> type, state, day and amount of every alert, oldest fact first
     */
    private function alerts(): array
    {
        return DB::table('alerts')->orderBy('occurred_on')->orderBy('type')->get()->map(fn (object $alert) => [$alert->type, $alert->state, $alert->occurred_on, $alert->amount_cents])->all();
    }

    /**
     * @return list<array{0: string, 1: string, 2: int}> name, state and number of payments of every recurring expense
     */
    private function recurrences(): array
    {
        return Recurrence::query()->orderBy('name')->get()->map(fn (Recurrence $each) => [$each->name, $each->state->value, $each->payments()->count()])->all();
    }

    public function test_statements_imported_again_or_cancelled_never_double_a_recurring_expense_or_an_alert(): void
    {
        // A statement is imported: the account is due, and the page that opens works it out — once.
        $this->import(self::SPRING, 'printemps.csv');
        $this->assertTrue($this->due());
        $this->assertSame(0, DB::table('recurrences')->count());
        Livewire::test(Recurrences::class)->assertSee('À confirmer (2)');
        $this->assertFalse($this->due());
        $proposed = [['Electra Energie', 'proposed', 3], ['Streamflix', 'proposed', 3]];
        $asked = [['subscription', 'open', '2026-05-05', -1349], ['recurrence', 'open', '2026-05-12', -5510]];
        $this->assertSame([$proposed, $asked], [$this->recurrences(), $this->alerts()]);
        // Opening pages again writes nothing: nothing is due.
        $stamp = DB::table('alerts')->orderBy('id')->pluck('updated_at', 'id')->all();
        Livewire::test(Alerts::class)->assertSee('Les alertes à traiter (2)');
        Livewire::test(Recurrences::class);
        $this->assertSame([$stamp, 2], [DB::table('alerts')->orderBy('id')->pluck('updated_at', 'id')->all(), DB::table('recurrences')->count()]);

        // The same statement again: every line is found, nothing is created — and nothing is proposed or asked twice.
        // Worked out again a moment later, with the same lines: no alert is written again either.
        $this->import(self::SPRING, 'printemps-bis.csv');
        $this->travel(5)->minutes();
        Livewire::test(Recurrences::class)->call('detect');
        $this->assertSame([7, $proposed, $asked], [DB::table('transactions')->count(), $this->recurrences(), $this->alerts()]);
        $this->assertSame($stamp, DB::table('alerts')->orderBy('id')->pluck('updated_at', 'id')->all());

        // She follows the subscription. The statement of June overlaps the first one and brings a new price.
        $streamflix = Recurrence::query()->where('label_key', 'STREAMFLIX')->sole();
        Livewire::test(Recurrences::class)->call('confirm', $streamflix->id, 'subscription')->assertHasNoErrors();
        $june = $this->import(self::JUNE, 'juin.csv');
        $this->assertSame([9, true], [DB::table('transactions')->count(), $this->due()]);
        Livewire::test(Alerts::class)->assertSee('Les alertes à traiter (2)')->assertSee('Hausse de tarif potentielle');
        // A question still open tells the facts as they are now — the bill was last paid on the 12th of June —;
        // the one she answered keeps what she answered on.
        $withJune = [['subscription', 'confirmed', '2026-05-05', -1349], ['price_increase', 'open', '2026-06-05', -1499], ['recurrence', 'open', '2026-06-12', -7090]];
        $this->assertSame([[['Electra Energie', 'proposed', 4], ['Streamflix', 'confirmed', 4]], $withJune], [$this->recurrences(), $this->alerts()]);
        // June again, twice: the same alerts, the same recurring expenses.
        $again = [$this->import(self::JUNE, 'juin-bis.csv'), $this->import(self::JUNE, 'juin-ter.csv')];
        Livewire::test(Alerts::class);
        Livewire::test(Recurrences::class)->call('detect');
        $this->assertSame([9, 2, $withJune], [DB::table('transactions')->count(), DB::table('recurrences')->count(), $this->alerts()]);

        // The imports of June are cancelled — those that only found its lines, then the one that created them: the two lines
        // go, and with them the question about a price nobody pays any more. What she decided stays: the subscription is
        // followed, with the payments that are left.
        foreach ([...$again, $june] as $import) {
            $import->cancel();
        }
        $this->assertSame([7, true], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->due()]);
        Livewire::test(Alerts::class)->assertSee('Les alertes à traiter (1)')->assertDontSee('Hausse de tarif');
        $this->assertSame([[['Electra Energie', 'proposed', 3], ['Streamflix', 'confirmed', 3]], [['subscription', 'confirmed', '2026-05-05', -1349], ['recurrence', 'open', '2026-05-12', -5510]]], [$this->recurrences(), $this->alerts()]);

        // Imported again: the price is asked about again, once.
        $this->import(self::JUNE, 'juin-encore.csv');
        Livewire::test(Alerts::class)->assertSee('Les alertes à traiter (2)');
        $this->assertSame($withJune, $this->alerts());
        // Answered, it is never asked again — however often everything is worked out.
        Livewire::test(Alerts::class)->call('decide', Alert::query()->where('type', 'price_increase')->sole()->id, 'confirmed')->assertHasNoErrors();
        Livewire::test(Recurrences::class)->call('detect')->call('detect');
        $this->assertSame([['subscription', 'confirmed', '2026-05-05', -1349], ['price_increase', 'confirmed', '2026-06-05', -1499], ['recurrence', 'open', '2026-06-12', -7090]], $this->alerts());
        // No line was ever written by a detection: seven of spring, two of June.
        $this->assertSame(9, DB::table('transactions')->whereNull('deleted_at')->count());
    }
}
