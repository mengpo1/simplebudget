<?php

namespace Tests\Feature\Households;

use App\Finance\Period;
use App\Health\Coverage;
use App\Livewire\Health;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * AD-024 (A1), R-29: a health refund set between a private line of the person who leaves and a line
 * of a joint account is undone with the change of household — nobody would see both lines any more,
 * and the refund would stay taken for ever. Nothing is erased, and nothing changes for the members.
 */
class DepartureHealthTest extends HouseholdCase
{
    /**
     * What a person reads of one expense: paid, refunded, left to pay, excess and state.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: string}|null nothing when the expense is none of theirs
     */
    private function read(User $reader, Transaction $expense): ?array
    {
        $this->signIn($reader);
        $row = collect(Coverage::of(Period::year(2026))['rows'])->first(fn (array $row) => $row['line']->id === $expense->id);

        return $row === null ? null : [$row['paid'], $row['refunded'], $row['remaining'], $row['excess'], $row['state']];
    }

    /**
     * The refunds that wait for a person, by label: what is left of each.
     *
     * @return array<string, int>
     */
    private function waiting(User $reader): array
    {
        $this->signIn($reader);

        return collect(Coverage::refunds())->mapWithKeys(fn (array $row) => [$row['line']->label => $row['available']])->all();
    }

    public function test_a_refund_set_between_a_private_and_a_joint_line_is_undone_and_nothing_else(): void
    {
        // 100,00 paid from the joint account. Bob received 70,00 on his own account and 10,00 on the joint one,
        // and set both against it; he also notes that 20,00 are still expected.
        $clinic = $this->line($this->alice, $this->joint, '2026-03-10', -10000, 'CARTE CLINIQUE DES LILAS', $this->common('health.care'));
        $cpam = $this->line($this->bob, $this->bobCourant, '2026-03-25', 7000, 'VIR CPAM PARIS');
        $mutual = $this->line($this->bob, $this->joint, '2026-03-28', 1000, 'VIR MUTUELLE COMMUNE');
        $this->signIn($this->bob);
        $mixed = Reimbursement::attach($clinic, $cpam, 7000);
        $common = Reimbursement::attach($clinic, $mutual, 1000);
        HealthFollowup::expect($clinic, 2000);
        // And an expense of his own, 40,00, of which 25,00 came back on his savings.
        $pharmacy = $this->line($this->bob, $this->bobCourant, '2026-04-02', -4000, 'CARTE PHARMACIE DU PARC', $this->common('health.pharmacy'));
        $own = Reimbursement::attach($pharmacy, $this->line($this->bob, $this->bobLivret, '2026-04-20', 2500, 'VIR MUTUELLE BOB'), 2500);

        // Bob sees 80,00 refunded; Alice and Chloé, who do not see his account, 10,00.
        $this->assertSame([10000, 8000, 2000, 0, 'partial'], $this->read($this->bob, $clinic));
        $this->assertSame([10000, 1000, 9000, 0, 'partial'], $this->read($this->alice, $clinic));
        $this->assertSame([10000, 1000, 9000, 0, 'partial'], $this->read($this->chloe, $clinic));
        $this->assertSame([4000, 2500, 1500, 0, 'partial'], $this->read($this->bob, $pharmacy));
        $joint = DB::table('accounts')->whereNotNull('household_id')->select('id');
        $ofTheHousehold = fn (): array => [
            $this->rows('transactions', fn ($line) => $line->whereIn('account_id', $joint)),
            $this->rows('transaction_versions', fn ($version) => $version->whereIn('account_id', $joint)),
            $this->rows('health_followups'),
            $this->rows('reimbursements', fn ($relation) => $relation->where('id', '!=', $mixed->id)),
            $this->rows('categories', fn ($category) => $category->whereNotNull('household_id')),
        ];
        $before = $ofTheHousehold();
        $relation = $this->rows('reimbursements', fn ($row) => $row->where('id', $mixed->id))[0];

        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // The relation is marked as undone, by nobody, and kept; the two others are as they were.
        $this->assertSame(
            array_merge($relation, ['undone_at' => '2026-06-15 12:05:00', 'undone_by' => null, 'updated_at' => '2026-06-15 12:05:00']),
            $this->rows('reimbursements', fn ($row) => $row->where('id', $mixed->id))[0],
        );
        $this->assertSame(3, DB::table('reimbursements')->count());
        // Nothing of the household was written: neither the expense, its category, its history, its follow-up —
        // what Bob said of it stays —, nor the relation between its two joint lines.
        $this->assertSame($before, $ofTheHousehold());
        $this->assertSame([10000, 1000, 9000, 0, 'partial'], $this->read($this->alice, $clinic));
        $this->assertSame([10000, 1000, 9000, 0, 'partial'], $this->read($this->chloe, $clinic));
        $this->signIn($this->alice);
        $this->assertSame([$common->id], Reimbursement::query()->pluck('id')->all());
        $this->assertSame(2000, HealthFollowup::query()->findOrFail($clinic->id)->expected_cents);

        // Bob keeps what is his alone: his own expense, its refund, and the 70,00 — free again, still a health refund.
        $this->assertNull($this->read($this->bob, $clinic));
        $this->assertSame([4000, 2500, 1500, 0, 'partial'], $this->read($this->bob, $pharmacy));
        $this->assertSame(['VIR CPAM PARIS' => 7000], $this->waiting($this->bob));
        $this->signIn($this->bob);
        $this->assertSame([$own->id], Reimbursement::query()->pluck('id')->all());
        $this->assertSame(0, Reimbursement::consumed($cpam->id));
        // He sets it against his own expense, for what is left of it: 15,00.
        Reimbursement::attach($pharmacy, Transaction::query()->findOrFail($cpam->id), 1500);
        $this->assertSame([4000, 4000, 0, 0, 'full'], $this->read($this->bob, $pharmacy));
        $this->assertSame(['VIR CPAM PARIS' => 5500], $this->waiting($this->bob));
        // And its amount is his to correct again, down to what is still set against expenses.
        Transaction::query()->findOrFail($cpam->id)->update(['amount_cents' => 6000]);
        $this->assertSame(['VIR CPAM PARIS' => 4500], $this->waiting($this->bob));

        // A member undoes what Bob had set between the two joint lines, like any relation they see.
        $this->signIn($this->alice);
        Reimbursement::query()->findOrFail($common->id)->undo();
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($this->alice, $clinic));
    }

    public function test_the_history_says_that_a_change_of_household_undid_it(): void
    {
        $clinic = $this->line($this->alice, $this->joint, '2026-03-10', -10000, 'CARTE CLINIQUE DES LILAS', $this->common('health.care'));
        $cpam = $this->line($this->bob, $this->bobCourant, '2026-03-25', 7000, 'VIR CPAM PARIS');
        $this->signIn($this->bob);
        Reimbursement::attach($clinic, $cpam, 7000);

        $this->move($this->bob, null)->assertHasNoErrors();
        $this->assertSame(['VIR CPAM PARIS' => 7000], $this->waiting($this->bob));
        // Back in the household, Bob sees both lines again: the relation does not hold again, and its history
        // names nobody — to him alone, the others never saw it.
        $this->move($this->bob, $this->martin)->assertHasNoErrors();

        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($this->bob, $clinic));
        $this->assertSame(['VIR CPAM PARIS' => 7000], $this->waiting($this->bob));
        Livewire::actingAs($this->bob)->withQueryParams(['detail' => $clinic->id])->test(Health::class)
            ->assertSee('Remboursements de «')
            ->assertSee('dissocié le 15/06/2026 lors d\'un changement de foyer')
            ->assertDontSee('dissocié le 15/06/2026 par');
        Livewire::actingAs($this->alice)->withQueryParams(['detail' => $clinic->id])->test(Health::class)
            ->assertSee('Aucun remboursement n\'est associé à cette dépense.', false)
            ->assertDontSee('changement de foyer')->assertDontSee('CPAM');
        // He sets it again, as before.
        $this->signIn($this->bob);
        Reimbursement::attach($clinic, Transaction::query()->findOrFail($cpam->id), 7000);
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($this->bob, $clinic));
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($this->alice, $clinic));
    }
}
