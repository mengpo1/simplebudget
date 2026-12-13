<?php

namespace Tests\Feature\Imports;

use App\Enums\RowOutcome;
use App\Imports\CsvProfile;
use App\Livewire\ImportPage;
use App\Livewire\Imports;
use App\Models\Account;
use App\Models\Household;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A line the user ties, among several possible transactions, to one that was deleted before (UX06-C01,
 * docs/FINANCE.md R-16): the operation is neither restored nor recreated, the line counts among those
 * set aside — not among those matched — and it keeps the transaction it was tied to, which later
 * statements, the cancellation and the restoration of that transaction go on reading as before.
 * Every expected figure is worked out by hand in the comments.
 */
class RemovedTiesTest extends TestCase
{
    use ReadsImportPages, RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $courant;

    protected function setUp(): void
    {
        parent::setUp();
        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->actingAs($this->alice);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $operations  date, label, amount, bank reference
     */
    private function preview(array $operations, bool $referenceIsUnique = false, string $name = 'releve.csv'): Import
    {
        $lines = ['Date;Libellé;Montant;Référence'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', [$operation[0], $operation[1], $operation[2], $operation[3] ?? '']);
        }
        $import = Import::start($this->courant, $name, implode("\r\n", $lines)."\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: 'Référence', referenceIsUnique: $referenceIsUnique,
        ));

        return $import;
    }

    /**
     * The scene: a statement imported the grocery of 04/02 (X), deleted since; a grocery of the same
     * amount entered by hand on 02/02 (M) is live. A statement that gives -40,00 on 04/02 under another
     * label may be either: the line is left to the user, with both.
     *
     * @return array{0: Transaction, 1: Transaction} X (removed), M (live)
     */
    private function scene(): array
    {
        $this->preview([['04/02/2026', 'CB EPICERIE', '-40,00']], name: 'janvier.csv')->confirm();
        $removed = Transaction::query()->where('label', 'CB EPICERIE')->sole();
        $removed->delete();
        $live = Transaction::factory()->on($this->courant)->create(['amount_cents' => -4000, 'booked_on' => '2026-02-02', 'label' => 'Courses lundi']);

        return [$removed, $live];
    }

    private function row(Import $import, int $position = 1): ImportRow
    {
        return $import->rows()->where('position', $position)->sole();
    }

    private function balance(): ?int
    {
        return $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31'));
    }

    /** @return array<string, int> */
    private function outcomes(Import $import): array
    {
        return $import->rows()->get()->countBy(fn (ImportRow $row) => $row->outcome->value)->sortKeys()->all();
    }

    public function test_an_ambiguous_line_tied_to_a_removed_operation_is_set_aside_and_keeps_its_tie(): void
    {
        [$removed, $live] = $this->scene();
        // 1 000,00 - 40,00 (M); X is removed.
        $this->assertSame(96000, $this->balance());
        $versions = DB::table('transaction_versions')->count();

        $import = $this->preview([['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $this->assertSame('ambiguous', $this->row($import)->classification->value);
        $this->assertEqualsCanonicalizing([$removed->id, $live->id], $this->row($import)->candidates);

        // What each choice plans, and the transaction kept with it.
        $plans = [];
        foreach ([['match', $live->id], ['create', null], ['skip', null], ['match', $removed->id]] as [$decision, $id]) {
            $import->decide(1, $decision, $id);
            $line = $this->row($import);
            $plans[] = [$decision, $line->planned(), $line->target()];
        }
        $this->assertSame([
            ['match', RowOutcome::Matched, $live->id],      // an operation of the register: matched, left as it is
            ['create', RowOutcome::Created, null],          // another operation: created when asked
            ['skip', RowOutcome::Skipped, null],            // set aside, tied to nothing
            ['match', RowOutcome::Skipped, $removed->id],   // deleted before and not recreated: set aside, still tied to it
        ], $plans);

        // The preview says so before confirming: one line set aside, deleted before; none matched.
        $page = Livewire::test(ImportPage::class, ['id' => $import->id]);
        $text = self::pageText($page);
        foreach ([' À créer 0 ', ' Déjà dans le registre, à rapprocher 0 ', ' À ignorer 1 dont 1 supprimée(s) précédemment '] as $tile) {
            $this->assertStringContainsString($tile, $text);
        }

        $page->call('confirm')->assertHasNoErrors();
        $this->assertSame(['skipped' => 1], $this->outcomes($import));
        // The tie is kept: the line still says which operation the bank gave again.
        $this->assertSame($removed->id, $this->row($import)->transaction_id);
        // Neither restored nor recreated; no amount, no balance, no history changed.
        $this->assertTrue($removed->fresh()->trashed());
        $this->assertSame(2, DB::table('transactions')->count());
        $this->assertSame(96000, $this->balance());
        $this->assertSame($versions, DB::table('transaction_versions')->count());

        // The report and the history say the same as the preview.
        $text = self::pageText($page);
        foreach ([' Créées 0 ', ' Rapprochées 0 ', ' Ignorées 1 dont 1 supprimée(s) précédemment '] as $tile) {
            $this->assertStringContainsString($tile, $text);
        }
        $page->call('showAllLines');
        $this->assertStringContainsString('Ignorée ↔ 04/02/2026 · CB EPICERIE (supprimée)', self::pageText($page));
        $this->assertStringContainsString('0 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 1 ignorée(s), 0 invalide(s)', self::pageText(Livewire::test(Imports::class)));

        // Nobody else sees the line nor what it is tied to.
        $this->actingAs($this->bob);
        $this->assertSame(0, ImportRow::query()->where('import_id', $import->id)->count());
        $this->assertNull(Import::query()->find($import->id));
    }

    public function test_later_statements_restoration_and_cancellation_read_the_tie_as_before(): void
    {
        [$removed, $live] = $this->scene();
        $statement = [['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']];
        $first = $this->preview($statement);
        $first->decide(1, 'match', $removed->id);
        $first->confirm();

        // The same statement again: its line is known, as the operation deleted before — never recreated unasked.
        $again = $this->preview($statement);
        $this->assertSame('deleted', $this->row($again)->classification->value);
        $again->confirm();
        $this->assertSame(['skipped' => 1], $this->outcomes($again));
        $this->assertSame(96000, $this->balance());

        // Restored by hand, the operation is the one the statements gave: found again, matched, never doubled.
        $removed->restore();
        // 1 000,00 - 40,00 (M) - 40,00 (X) = 920,00.
        $this->assertSame(92000, $this->balance());
        $third = $this->preview($statement);
        $this->assertSame('probable', $this->row($third)->classification->value);
        $this->assertSame([$removed->id], $this->row($third)->candidates);
        $third->confirm();
        $this->assertSame(['matched' => 1], $this->outcomes($third));
        $this->assertSame(3 - 1, DB::table('transactions')->whereNull('deleted_at')->count());   // X and M
        $this->assertSame(92000, $this->balance());

        // The first import cancelled: it created nothing, so nothing is removed; its line keeps its tie and its result.
        $this->assertSame(['remove' => [], 'corrected' => [], 'transfer' => [], 'shared' => [], 'already_removed' => 0, 'untouched' => 1], $first->cancellation());
        $first->cancel();
        $this->assertSame([$removed->id, RowOutcome::Skipped], [$this->row($first)->transaction_id, $this->row($first)->outcome]);
        $this->assertSame(92000, $this->balance());
        $this->assertSame($live->id, Transaction::query()->whereKey($live->id)->value('id'));
    }

    public function test_recreating_on_request_and_cancelling_the_import_that_created_the_operation_restored_since(): void
    {
        [$removed, $live] = $this->scene();
        $statement = [['04/02/2026', 'CB EPICERIE DU COIN', '-40,00', 'OP-9']];

        // Asked, the line is another operation: created, and nothing else moves. 1 000,00 - 40,00 (M) - 40,00 = 920,00.
        $created = $this->preview($statement, true);
        $created->decide(1, 'create');
        $created->confirm();
        $this->assertSame(['created' => 1], $this->outcomes($created));
        $this->assertSame(92000, $this->balance());
        $this->assertTrue($removed->fresh()->trashed());
        $created->cancel();
        $this->assertSame(96000, $this->balance());

        // Tied to X with an identifier, and set aside: a later statement with that identifier finds X, deleted before.
        $tied = $this->preview($statement, true);
        $tied->decide(1, 'match', $removed->id);
        $tied->confirm();
        $later = $this->preview([['04/02/2026', 'CB EPICERIE AUTREMENT', '-40,00', 'OP-9']], true);
        $this->assertSame(['deleted', [$removed->id]], [$this->row($later)->classification->value, $this->row($later)->candidates]);

        // X restored by hand, then the import that created it cancelled: another confirmed import found it, so it stays.
        $removed->restore();
        $origin = Import::query()->where('filename', 'janvier.csv')->sole();
        $this->assertSame([$removed->id], $origin->cancellation()['shared']);
        $origin->cancel();
        $this->assertFalse($removed->fresh()->trashed());
        // 1 000,00 - 40,00 (M) - 40,00 (X) = 920,00.
        $this->assertSame(92000, $this->balance());
        $this->assertSame($live->id, Transaction::query()->whereKey($live->id)->value('id'));
    }

    public function test_a_cancelled_import_no_longer_holds_the_tie_to_a_removed_operation(): void
    {
        [$removed, $live] = $this->scene();
        $first = $this->preview([['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $first->decide(1, 'match', $removed->id);
        $first->confirm();
        $first->cancel();
        $this->assertTrue($removed->fresh()->trashed());

        // As if that import had never been: the line is left to the user again, with both operations.
        $again = $this->preview([['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $this->assertSame('ambiguous', $this->row($again)->classification->value);
        $this->assertEqualsCanonicalizing([$removed->id, $live->id], $this->row($again)->candidates);
    }

    public function test_a_tie_whose_operation_was_removed_or_restored_since_the_preview_is_not_confirmed_as_shown(): void
    {
        [$removed, $live] = $this->scene();
        $statement = [['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']];

        // Shown set aside, then restored elsewhere before confirming: nothing is written, the preview is shown again.
        $import = $this->preview($statement);
        $import->decide(1, 'match', $removed->id);
        $page = Livewire::test(ImportPage::class, ['id' => $import->id]);
        $this->assertStringContainsString(' À ignorer 1 dont 1 supprimée(s) précédemment ', self::pageText($page));
        $removed->restore();
        $page->call('confirm')->assertHasErrors('import');
        $this->assertSame(['draft', null], [$import->fresh()->status, $this->row($import)->outcome]);
        $this->assertSame(2, DB::table('transactions')->count());
        // What is shown now is what confirming does now: matched with the operation, live again.
        $this->assertStringContainsString(' Déjà dans le registre, à rapprocher 1 ', self::pageText($page));
        $page->call('confirm')->assertHasNoErrors();
        $this->assertSame(['matched' => 1], $this->outcomes($import));
        $this->assertSame($removed->id, $this->row($import)->transaction_id);
        // 1 000,00 - 40,00 (M) - 40,00 (X, restored) = 920,00: nothing created.
        $this->assertSame(92000, $this->balance());
    }

    public function test_a_tie_to_a_live_operation_removed_since_the_preview_writes_nothing_and_is_asked_again(): void
    {
        [$removed, $live] = $this->scene();
        $import = $this->preview([['04/02/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $import->decide(1, 'match', $live->id);
        $seen = $import->state();

        // M removed elsewhere after the preview: the preview shown is no longer true, and nothing is written.
        $live->delete();
        $refusal = fn () => rescue(fn () => $import->confirm($import->state()), fn ($refused) => $refused->getMessage(), false);
        $this->assertSame(DomainException::class, rescue(fn () => $import->confirm($seen), fn ($refused) => $refused::class, false));
        $this->assertNotSame($seen, $import->state());
        // Compared again with the register, the line changed: M, entered by hand and removed, is no longer one of
        // its operations (R-15). The choice made on it is forgotten, nothing is written, and the preview is shown again.
        $this->assertStringContainsString('Cette prévisualisation n’est plus à jour', (string) $refusal());
        $line = $this->row($import);
        $this->assertSame(['deleted', [$removed->id], null, null], [$line->classification->value, $line->candidates, $line->decision, $line->outcome]);
        $this->assertSame(0, DB::table('transactions')->whereNull('deleted_at')->count());   // X and M removed, nothing written

        // Confirmed on the preview as it is now: the operation deleted before is not recreated.
        $import->confirm($import->state());
        $this->assertSame(['skipped' => 1], $this->outcomes($import));
        $this->assertTrue($removed->fresh()->trashed());
        $this->assertTrue($live->fresh()->trashed());
        $this->assertSame(100000, $this->balance());   // both removed: the opening balance alone
    }

    public function test_identical_operations_keep_their_number_and_references_keep_what_they_proved(): void
    {
        // Two strictly identical groceries, each with its bank identifier; the first one deleted since.
        $this->preview([['04/02/2026', 'CB EPICERIE', '-40,00', 'OP-1'], ['04/02/2026', 'CB EPICERIE', '-40,00', 'OP-2']], true, 'janvier.csv')->confirm();
        [$one, $two] = Transaction::query()->where('label', 'CB EPICERIE')->orderBy('id')->get()->all();
        $deleted = DB::table('import_rows')->where('reference', 'OP-1')->value('transaction_id');
        Transaction::withTrashed()->whereKey($deleted)->sole()->delete();
        $kept = $deleted === $one->id ? $two : $one;

        // The bank gives both again with their identifiers: certain for the live one, deleted before for the other.
        $again = $this->preview([['04/02/2026', 'CB EPICERIE', '-40,00', 'OP-1'], ['04/02/2026', 'CB EPICERIE', '-40,00', 'OP-2']], true);
        $this->assertSame(['deleted', 'certain'], $again->rows()->orderBy('position')->get()->map(fn (ImportRow $row) => $row->classification->value)->all());
        $again->confirm();
        $this->assertSame(['duplicate' => 1, 'skipped' => 1], $this->outcomes($again));
        // 1 000,00 - 40,00 (the grocery kept): one operation, never two, never none.
        $this->assertSame(96000, $this->balance());
        $this->assertSame([$kept->id], DB::table('transactions')->whereNull('deleted_at')->pluck('id')->all());

        // Under another label, with a text of unknown nature, both lines may be either operation: the user ties each.
        $third = $this->preview([['04/02/2026', 'CB EPICERIE DU COIN', '-40,00', 'LOT-9'], ['04/02/2026', 'CB EPICERIE DU COIN', '-40,00', 'LOT-9']]);
        $this->assertSame(['ambiguous', 'ambiguous'], $third->rows()->orderBy('position')->get()->map(fn (ImportRow $row) => $row->classification->value)->all());
        $third->decide(1, 'match', $deleted);
        $third->decide(2, 'match', $kept->id);
        $third->confirm();
        $this->assertSame([[RowOutcome::Skipped, $deleted], [RowOutcome::Matched, $kept->id]],
            $third->rows()->orderBy('position')->get()->map(fn (ImportRow $row) => [$row->outcome, $row->transaction_id])->all());
        $this->assertSame(96000, $this->balance());
        // That text is carried by two operations, the removed one included: it repeats, and the import keeps it so (R-15).
        $this->assertSame(['LOT-9'], $third->fresh()->repeated_references);
    }
}
