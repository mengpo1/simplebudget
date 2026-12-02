<?php

namespace Tests\Feature\Health;

use App\Enums\HealthPayer;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Health\Coverage;
use App\Imports\CsvProfile;
use App\Models\Import;
use App\Models\Reimbursement;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Statements imported, imported again and cancelled, and the health follow-up after each (REQ-19,
 * R-15, R-16, R-18): a line found again is changed in nothing, so a relation holds whatever is
 * imported; a line that a cancellation removes is treated as any removed line — its relations are
 * kept, count nowhere, and count again when it comes back. Synthetic statements, read on 15 June 2026.
 */
class HealthImportTest extends HealthCase
{
    private const CPAM = 'VIR SEPA CPAM DU RHONE';

    private const MUTUAL = 'VIR SEPA MUTUELLE DES LACS';

    /** March: 45,00 at the pharmacy, 100,00 at the doctor's, 70,00 from the health insurance. */
    private const SPRING = [
        ['03/03/2026', 'CARTE PHARMACIE DU PARC', '-45,00'],
        ['10/03/2026', 'CARTE DOCTEUR MARTIN', '-100,00'],
        ['24/03/2026', self::CPAM, '70,00'],
    ];

    /** The next statement gives the 24th of March again, then 30,00 from the mutual insurance and 31,50 from the health insurance. */
    private const APRIL = [
        ['24/03/2026', self::CPAM, '70,00'],
        ['02/04/2026', self::MUTUAL, '30,00'],
        ['14/04/2026', self::CPAM, '31,50'],
    ];

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $operations  date, label, amount
     */
    private function import(array $operations, string $name): Import
    {
        $lines = ['Date;Libellé;Montant'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', $operation);
        }
        $import = Import::start($this->courant, $name, implode("\r\n", $lines)."\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: null, referenceIsUnique: false,
        ));
        $import->confirm();

        return $import;
    }

    private function found(string $label, int $cents): Transaction
    {
        return Transaction::withTrashed()->where('label', $label)->where('amount_cents', $cents)->sole();
    }

    /**
     * @return array{0: int, 1: int, 2: int} paid, refunded and left, over 2026
     */
    private function totals(): array
    {
        return array_values(array_slice($this->coverage()['totals'], 0, 3));
    }

    private function relations(): string
    {
        return DB::table('reimbursements')->orderBy('id')->get()->toJson();
    }

    public function test_statements_imported_again_or_cancelled_leave_the_follow_up_true_to_the_register(): void
    {
        // The statement of March: two expenses the dictionary classifies as health, and a sum received that nobody classified.
        $spring = $this->import(self::SPRING, 'printemps.csv');
        [$pharmacy, $doctor, $cpam] = [$this->found('CARTE PHARMACIE DU PARC', -4500), $this->found('CARTE DOCTEUR MARTIN', -10000), $this->found(self::CPAM, 7000)];
        // 145,00 paid, nothing refunded. The 70,00 are income until a person says what they are; their label names the
        // health insurance, so they wait on the page without anything being written — for one of two expenses: a person chooses.
        $this->assertSame([[14500, 0, 14500], [self::CPAM => 7000], null, 7000], [$this->totals(), $this->waiting(), $cpam->category_id, Analysis::totals(Period::month(2026, 3))['income']]);
        $this->assertSame(['none', 2, null], [Coverage::refunds()[0]['classified'], Coverage::refunds()[0]['candidates'], Coverage::refunds()[0]['proposal']]);

        // She sets them against the doctor: that says they are a refund. They take the category of the doctor, by hand, and
        // are income no longer. 145,00 - 70,00 = 75,00 left.
        Reimbursement::attach($doctor, $cpam, 7000, HealthPayer::HealthInsurance);
        $this->assertSame([[14500, 7000, 7500], [$doctor->category_id, 'manual'], 0], [$this->totals(), [$cpam->refresh()->category_id, $cpam->category_source?->value], Analysis::totals(Period::month(2026, 3))['income']]);
        $relations = $this->relations();
        $register = DB::table('transactions')->orderBy('id')->get()->toJson();

        // The same statement again: every line is found, none is created, none is changed — nor is any relation.
        $again = $this->import(self::SPRING, 'printemps-bis.csv');
        $this->assertSame([3, $register, $relations, [14500, 7000, 7500]], [DB::table('transactions')->count(), DB::table('transactions')->orderBy('id')->get()->toJson(), $this->relations(), $this->totals()]);
        $this->assertSame('manual', $cpam->refresh()->category_source?->value);

        // The next statement overlaps the first. What the health insurance pays next is classified as the first refund
        // was (R-18). The mutual insurance is new: nobody said anything of it yet, and nothing is written about it.
        // Both wait: the one as a refund already, the other because its label names a mutual insurer.
        $april = $this->import(self::APRIL, 'avril.csv');
        [$mutual, $second] = [$this->found(self::MUTUAL, 3000), $this->found(self::CPAM, 3150)];
        $this->assertSame([5, [$cpam->category_id, 'learned'], null], [DB::table('transactions')->count(), [$second->category_id, $second->category_source?->value], $mutual->category_id]);
        $this->assertSame([[self::CPAM => 3150, self::MUTUAL => 3000], $relations, [14500, 7000, 7500]], [$this->waiting(), $this->relations(), $this->totals()]);
        $this->assertSame(['health', 'none'], array_column(Coverage::refunds(), 'classified'));
        // The 30,00 of the mutual insurance cover the rest of the doctor: 145,00 - 70,00 - 30,00 = 45,00 left.
        Reimbursement::attach($doctor, $mutual, 3000, HealthPayer::Mutual);
        $this->assertSame([[14500, 10000, 4500], [10000, 10000, 0, 0, 'full']], [$this->totals(), $this->read($doctor)]);

        // The statement of April is cancelled: its two lines go to the removed operations. The refund of the mutual
        // insurance refunds nothing while it is away — 75,00 left again —, and its relation is kept.
        $this->assertCount(2, $april->cancel()['remove']);
        $this->assertSame([3, [14500, 7000, 7500], [10000, 7000, 3000, 0, 'partial'], []], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->totals(), $this->read($doctor), $this->waiting()]);
        $this->assertSame(2, DB::table('reimbursements')->whereNull('undone_at')->count());
        // Restored from the removed operations, it counts again, without anything to do again.
        Transaction::onlyTrashed()->findOrFail($mutual->id)->restore();
        $this->assertSame([[14500, 10000, 4500], [10000, 10000, 0, 0, 'full']], [$this->totals(), $this->read($doctor)]);

        // The statements of March are cancelled too — the one that only found its lines, then the one that created them:
        // the three lines go. No medical expense is left; the relations are still on record.
        $this->assertSame([], $again->cancel()['remove']);
        $this->assertCount(3, $spring->cancel()['remove']);
        $this->assertSame([1, [0, 0, 0], [], 2], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->totals(), $this->coverage()['rows'], DB::table('reimbursements')->whereNull('undone_at')->count()]);
        // The refund of the mutual insurance, still there, is still taken by the expense that went: it says so, until that is undone.
        $held = collect(Coverage::refunds())->sole();
        $this->assertSame([$mutual->id, 0, false, [[$doctor->id, 'expense']]], [$held['line']->id, $held['available'], $held['pending'], array_map(fn (array $stale) => [$stale['relation']->expense_id, $stale['lost']], $held['stale'])]);
        // The doctor is restored: what is still there of its refunds counts — 30,00 —, the removed refund does not: 70,00 left.
        Transaction::onlyTrashed()->findOrFail($doctor->id)->restore();
        $this->assertSame([[10000, 3000, 7000, 0, 'partial'], [10000, 3000, 7000], []], [$this->read($doctor), $this->totals(), Coverage::refunds()]);
        $this->assertSame($pharmacy->id, Transaction::onlyTrashed()->findOrFail($pharmacy->id)->id);
    }
}
