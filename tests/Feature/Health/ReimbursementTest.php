<?php

namespace Tests\Feature\Health;

use App\Enums\CategoryKind;
use App\Enums\HealthPayer;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Health\Coverage;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\Transfer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Health refunds set against medical expenses (REQ-19, AD-022; INV-14): a relation between two
 * lines of the register, which writes no line and moves no amount and no day. What is left to pay
 * of an expense, the refund never set against more than was received, the lines changed, removed
 * and restored afterwards, and the bank totals that stay what they were.
 *
 * Every expected amount is worked out by hand in the comments, from the lines written in each test.
 */
class ReimbursementTest extends HealthCase
{
    private const DOCTOR = 'CARTE DOCTEUR MARTIN';

    private const PHARMACY = 'CARTE PHARMACIE DU PARC';

    private const CPAM = 'VIR SEPA CPAM DU RHONE';

    private const MUTUAL = 'VIR SEPA MUTUELLE DES LACS';

    /**
     * @return array{0: int, 1: int, 2: int} income, expenses and flow balance of a month of 2026
     */
    private function flows(int $month): array
    {
        $totals = Analysis::totals(Period::month(2026, $month));

        return [$totals['income'], $totals['expense'], $totals['flow_balance']];
    }

    /**
     * @return array<string, list<array{0: ?string, 1: int, 2: int}>> for expenses and for income: code of the category, total and number of lines
     */
    private function categories(int $month): array
    {
        return array_map(
            fn (array $rows) => array_map(fn (array $row) => [$row['category']?->code, $row['total'], $row['count']], $rows),
            Analysis::byCategory(Period::month(2026, $month)),
        );
    }

    /** What the register holds, line by line: to see that a reconciliation writes no line and moves none. */
    private function register(): string
    {
        return DB::table('transactions')->orderBy('id')->get(['id', 'account_id', 'amount_cents', 'booked_on', 'label', 'deleted_at'])->toJson();
    }

    public function test_an_expense_goes_from_unrefunded_to_refunded_by_two_payers(): void
    {
        // A pharmacy, 45,00: the dictionary classifies it as health when it is written.
        $expense = $this->line($this->courant, '2026-03-10', -4500, self::PHARMACY);
        $this->assertSame('health.pharmacy', $expense->category?->code);
        // Nothing refunded: 45,00 paid, 45,00 left.
        $this->assertSame([4500, 0, 4500, 0, 'none'], $this->read($expense));
        $this->assertSame(['paid' => 4500, 'refunded' => 0, 'remaining' => 4500, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0], $this->coverage()['totals']);

        // The health insurance pays 30,00 back: until a person says what it is, the sum is income of March.
        $cpam = $this->line($this->courant, '2026-03-20', 3000, self::CPAM);
        $this->assertSame([null, 3000], [$cpam->category_id, $this->flows(3)[0]]);
        $written = $this->register();
        $first = Reimbursement::attach($expense, $cpam, 3000, HealthPayer::HealthInsurance);
        // 45,00 - 30,00 = 15,00 left. No line was written, and none changed its amount or its day.
        $this->assertSame([4500, 3000, 1500, 0, 'partial'], $this->read($expense));
        $this->assertSame($written, $this->register());

        // The mutual insurance pays the rest in April: 45,00 - 30,00 - 15,00 = 0.
        $mutual = $this->line($this->courant, '2026-04-02', 1500, self::MUTUAL);
        $written = $this->register();
        Reimbursement::attach($expense, $mutual, 1500, HealthPayer::Mutual);
        $this->assertSame([4500, 4500, 0, 0, 'full'], $this->read($expense));
        $this->assertSame(['paid' => 4500, 'refunded' => 4500, 'remaining' => 0, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0], $this->coverage()['totals']);
        $this->assertSame([], $this->waiting());

        // Each relation keeps its author and its amount; each refund keeps who paid it.
        $this->assertSame([[3000, $this->alice->id, null], [1500, $this->alice->id, null]], Reimbursement::query()->orderByDesc('amount_cents')->get()->map(fn (Reimbursement $relation) => [$relation->amount_cents, $relation->created_by, $relation->undone_at])->all());
        $this->assertSame($first->id, $this->relation($expense, $cpam)->id);
        $this->assertSame([HealthPayer::HealthInsurance, HealthPayer::Mutual], [HealthFollowup::query()->findOrFail($cpam->id)->payer, HealthFollowup::query()->findOrFail($mutual->id)->payer]);
        // No line was written, and none changed its amount or its day.
        $this->assertSame($written, $this->register());
        $this->assertSame(3, DB::table('transactions')->count());
        // The refunds took the category of the expense, as a choice made by hand that their history keeps (R-18).
        $this->assertSame([[$expense->category_id, 'manual'], [$expense->category_id, 'manual']], [[$cpam->refresh()->category_id, $cpam->category_source?->value], [$mutual->refresh()->category_id, $mutual->category_source?->value]]);
        $this->assertSame([[null, $this->alice->id], ['manual', $this->alice->id]], DB::table('transaction_versions')->where('transaction_id', $cpam->id)->orderBy('id')->get()->map(fn (object $version) => [$version->category_source, $version->user_id])->all());
    }

    public function test_one_refund_covers_several_expenses_and_never_more_than_was_received(): void
    {
        // Three expenses in March — 25,00, 40,00 and 30,00 — and one transfer of 80,00 from the health insurance.
        $pharmacy = $this->line($this->courant, '2026-03-02', -2500, self::PHARMACY);
        $doctor = $this->line($this->courant, '2026-03-05', -4000, self::DOCTOR);
        $laboratory = $this->line($this->courant, '2026-03-09', -3000, 'CARTE LABORATOIRE BIOSUD');
        $grouped = $this->line($this->courant, '2026-03-25', 8000, self::CPAM);

        Reimbursement::attach($pharmacy, $grouped, 2500, HealthPayer::HealthInsurance);
        Reimbursement::attach($doctor, $grouped, 4000);
        // 80,00 - 25,00 - 40,00 = 15,00 are left of the refund: it waits, and takes no more than that.
        $this->assertSame([self::CPAM => 1500], $this->waiting());
        $this->assertStringContainsString('n’a que '.$this->euros('15,00').' de disponible', $this->refusal(fn () => Reimbursement::attach($laboratory, $grouped, 3000)));
        $this->assertSame([3000, 0, 3000, 0, 'none'], $this->read($laboratory));
        Reimbursement::attach($laboratory, $grouped, 1500);
        // The laboratory: 30,00 - 15,00 = 15,00 left. Nothing is left of the refund.
        $this->assertSame([3000, 1500, 1500, 0, 'partial'], $this->read($laboratory));
        $this->assertSame([], $this->waiting());
        // 25,00 + 40,00 + 30,00 = 95,00 paid; 80,00 refunded; 15,00 left.
        $this->assertSame([9500, 8000, 1500], array_values(array_slice($this->coverage()['totals'], 0, 3)));
        $this->assertSame(8000, Reimbursement::consumed($grouped->id));

        // An amount is strictly positive.
        foreach ([0, -100] as $cents) {
            $this->assertSame('Le montant imputé est strictement positif.', $this->refusal(fn () => Reimbursement::attach($laboratory, $grouped, $cents)));
        }
        $this->assertSame(3, DB::table('reimbursements')->count());
    }

    public function test_a_refund_larger_than_the_expense_leaves_its_surplus_unallocated(): void
    {
        // 20,00 paid; 50,00 received.
        $expense = $this->line($this->courant, '2026-04-10', -2000, self::PHARMACY);
        $refund = $this->line($this->courant, '2026-04-20', 5000, self::MUTUAL);

        // Only what is left of the expense is set against it; nothing is written by the refusal.
        $this->assertStringContainsString('Le reste à charge de cette dépense est de '.$this->euros('20,00'), $this->refusal(fn () => Reimbursement::attach($expense, $refund, 5000, HealthPayer::Mutual)));
        $this->assertSame([0, null, 0], [DB::table('reimbursements')->count(), $refund->refresh()->category_id, DB::table('health_followups')->count()]);
        Reimbursement::attach($expense, $refund, 2000, HealthPayer::Mutual);
        $this->assertSame([2000, 2000, 0, 0, 'full'], $this->read($expense));
        // The surplus — 50,00 - 20,00 = 30,00 — is set against nothing, and shows on the refund.
        $surplus = collect(Coverage::refunds())->sole();
        $this->assertSame([$refund->id, 3000, true, HealthPayer::Mutual, []], [$surplus['line']->id, $surplus['available'], $surplus['pending'], $surplus['payer'], $surplus['stale']]);

        // The expense takes nothing more, from this refund or from another.
        $other = $this->line($this->courant, '2026-04-22', 1000, self::CPAM);
        $this->assertSame('Cette dépense est déjà entièrement remboursée.', $this->refusal(fn () => Reimbursement::attach($expense, $other, 1000)));
        $this->assertStringContainsString('Le reste à charge de cette dépense est de '.$this->euros('20,00'), $this->refusal(fn () => Reimbursement::attach($expense, $refund, 2001)));
        // The surplus covers another expense: 35,00 paid, 30,00 refunded, 5,00 left.
        $second = $this->line($this->courant, '2026-04-12', -3500, self::DOCTOR);
        Reimbursement::attach($second, $refund, 3000);
        $this->assertSame([3500, 3000, 500, 0, 'partial'], $this->read($second));
        // Nothing is left of it. The 10,00 of the health insurance, which the expense could not take, still wait.
        $this->assertSame([self::CPAM => 1000], $this->waiting());
    }

    public function test_a_refund_received_a_month_later_stays_in_its_month(): void
    {
        // 100,00 paid in January, 70,00 received in February.
        $expense = $this->line($this->courant, '2026-01-20', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-02-10', 7000, self::CPAM);
        $this->assertSame(['expense' => [['health', -10000, 1]], 'income' => []], $this->categories(1));
        $this->assertSame(['expense' => [], 'income' => [[null, 7000, 1]]], $this->categories(2));

        Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);

        // The bank side: January, 100,00 of health expenses; February, 70,00 received back — the health
        // expenses of February are lowered by 70,00, and nothing is income.
        $this->assertSame(['expense' => [['health', -10000, 1]], 'income' => []], $this->categories(1));
        $this->assertSame(['expense' => [['health', 7000, 1]], 'income' => []], $this->categories(2));
        $this->assertSame([[0, -10000, -10000], [0, 7000, 7000]], [$this->flows(1), $this->flows(2)]);
        // No day moved: the refund is still of the 10th of February.
        $this->assertSame(['2026-01-20', '2026-02-10'], [$expense->refresh()->booked_on->toDateString(), $refund->refresh()->booked_on->toDateString()]);

        // The follow-up, on the day of the expense: 100,00 - 70,00 = 30,00 left for January, whenever the refund came.
        $january = $this->coverage(Period::month(2026, 1));
        $this->assertSame([10000, 7000, 3000], [$january['rows'][0]['paid'], $january['rows'][0]['refunded'], $january['rows'][0]['remaining']]);
        $this->assertSame([10000, 7000, 3000], array_values(array_slice($january['totals'], 0, 3)));
        // February paid no medical expense: the refund is no expense of that month.
        $this->assertSame([[], [0, 0, 0]], [$this->coverage(Period::month(2026, 2))['rows'], array_values(array_slice($this->coverage(Period::month(2026, 2))['totals'], 0, 3))]);
        $this->assertSame(3000, $this->coverage()['totals']['remaining']);
    }

    public function test_an_amount_is_corrected_a_relation_is_undone_and_the_history_stays(): void
    {
        $expense = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        $first = Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);

        // The same two lines again: the amount is corrected — 50,00 instead of 70,00 —, there is no second relation.
        $this->travel(2)->minutes();
        $second = Reimbursement::attach($expense, $refund, 5000);
        $this->assertSame([[7000, false], [5000, true]], DB::table('reimbursements')->orderBy('created_at')->get()->map(fn (object $row) => [$row->amount_cents, $row->undone_at === null])->all());
        $this->assertSame([$this->alice->id, $second->id], [$first->refresh()->undone_by, $this->relation($expense, $refund)->id]);
        // 100,00 - 50,00 = 50,00 left; 70,00 - 50,00 = 20,00 of the refund wait.
        $this->assertSame([10000, 5000, 5000, 0, 'partial'], $this->read($expense));
        $this->assertSame([self::CPAM => 2000], $this->waiting());
        // The same amount again changes nothing.
        $this->assertSame([$second->id, 2], [Reimbursement::attach($expense, $refund, 5000)->id, DB::table('reimbursements')->count()]);
        // A correction too stays within what was received: 70,00, whatever is already set between the two.
        $this->assertStringContainsString('n’a que '.$this->euros('70,00').' de disponible', $this->refusal(fn () => Reimbursement::attach($expense, $refund, 7001)));
        $this->travel(2)->minutes();
        Reimbursement::attach($expense, $refund, 7000);
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));

        // Undone: nothing is refunded any more, the whole refund waits again, and it keeps its category.
        $this->travel(2)->minutes();
        $third = $this->relation($expense, $refund);
        $third->undo();
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($expense));
        $this->assertSame([self::CPAM => 7000], $this->waiting());
        $this->assertSame([$expense->category_id, 'manual'], [$refund->refresh()->category_id, $refund->category_source?->value]);
        $this->assertNotNull($third->undone_at);
        $this->assertStringContainsString('déjà été défait', $this->refusal(fn () => $third->undo()));

        // Nothing was erased: three relations, each with its amount, its author and who undid it.
        $history = Coverage::relations($expense);
        $this->assertSame([[7000, 'Alice Martin', 'Alice Martin', false], [5000, 'Alice Martin', 'Alice Martin', false], [7000, 'Alice Martin', 'Alice Martin', false]], array_map(
            fn (array $entry) => [$entry['relation']->amount_cents, $entry['relation']->author?->name, $entry['relation']->undoer?->name, $entry['counts']],
            $history,
        ));
        $this->assertSame([3, 0], [DB::table('reimbursements')->count(), DB::table('reimbursements')->whereNull('undone_at')->count()]);
        // Set again afterwards: a new relation, the only one that holds.
        Reimbursement::attach($expense, $refund, 6000);
        $this->assertSame([[10000, 6000, 4000, 0, 'partial'], 4], [$this->read($expense), DB::table('reimbursements')->count()]);
    }

    public function test_a_refund_keeps_what_is_set_against_expenses_and_stops_counting_while_it_is_removed(): void
    {
        $expense = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);

        // 70,00 are set against an expense: the refund does not go below, nor change its sign.
        foreach ([6999, 0, -7000] as $cents) {
            $this->assertStringContainsString('défaites d’abord ces rapprochements', $this->refusal(fn () => $refund->fresh()->update(['amount_cents' => $cents])));
        }
        $this->assertSame(7000, $refund->refresh()->amount_cents);
        // In the register the refusal is said on the form, like any other.
        Livewire::actingAs($this->alice)->test(Transactions::class)->call('startEditing', $refund->id)->set('edit.amount', '60,00')->call('save')
            ->assertHasErrors('edit.amount')->assertSee('imputée à des dépenses de santé pour '.$this->euros('70,00').' : défaites d’abord ces rapprochements');
        $this->assertSame(7000, $refund->refresh()->amount_cents);
        // Above, it changes freely: 80,00 received leave 10,00 waiting; and back.
        $refund->update(['amount_cents' => 8000]);
        $this->assertSame([self::CPAM => 1000], $this->waiting());
        $refund->update(['amount_cents' => 7000]);
        // Its day and its label are corrected like those of any line.
        $refund->update(['booked_on' => '2026-03-18', 'label' => self::CPAM.' DOSSIER']);
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));

        // Removed, it refunds nothing: 100,00 are left. The relation is kept.
        $refund->delete();
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($expense));
        $this->assertSame(7000, $this->relation($expense, $refund)->amount_cents);
        // Meanwhile another refund covers the whole expense.
        $other = $this->line($this->courant, '2026-03-28', 10000, self::MUTUAL);
        Reimbursement::attach($expense, $other, 10000, HealthPayer::Mutual);
        $this->assertSame([10000, 10000, 0, 0, 'full'], $this->read($expense));
        // Restored, it counts again: 70,00 + 100,00 for 100,00 paid — 70,00 too many, to be checked; nothing left.
        $refund->restore();
        $this->assertSame([10000, 17000, 0, 7000, 'full'], $this->read($expense));
        $this->assertSame([10000, 17000, 0, 7000], array_values(array_slice($this->coverage()['totals'], 0, 4)));

        // Once its relation is undone, its amount is free again.
        $this->relation($expense, $refund)->undo();
        $refund->refresh()->update(['amount_cents' => 100]);
        $this->assertSame([[10000, 10000, 0, 0, 'full'], 100], [$this->read($expense), $refund->refresh()->amount_cents]);
    }

    public function test_an_expense_is_never_held_by_its_refunds(): void
    {
        $expense = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        $relation = Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);

        // Its amount is corrected whatever is set against it: 50,00 paid for 70,00 refunded — 20,00 too many, to be checked.
        $expense->update(['amount_cents' => -5000]);
        $this->assertSame([5000, 7000, 0, 2000, 'full'], $this->read($expense));
        $expense->update(['amount_cents' => -10000]);
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));

        // Removed: it is no expense any more, and its relation counts nowhere — but still takes its part of
        // the refund, on which it shows until it is undone.
        $expense->delete();
        $this->assertNull($this->read($expense));
        $this->assertSame(['paid' => 0, 'refunded' => 0, 'remaining' => 0, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0], $this->coverage()['totals']);
        $held = collect(Coverage::refunds())->sole();
        $this->assertSame([$refund->id, 0, false, [[$relation->id, 'expense']]], [$held['line']->id, $held['available'], $held['pending'], array_map(fn (array $stale) => [$stale['relation']->id, $stale['lost']], $held['stale'])]);
        $elsewhere = $this->line($this->courant, '2026-03-12', -2000, self::PHARMACY);
        $this->assertStringContainsString('n’a que '.$this->euros('0,00').' de disponible', $this->refusal(fn () => Reimbursement::attach($elsewhere, $refund, 100)));
        // Restored: it counts again, as before.
        $expense->restore();
        $this->assertSame([[10000, 7000, 3000, 0, 'partial'], []], [$this->read($expense), Coverage::refunds()]);

        // Classified elsewhere: no medical expense any more, the same treatment; back in health, it counts again.
        $expense->categorise($this->category('food.groceries'));
        $this->assertNull($this->read($expense));
        $this->assertSame([[$relation->id, 'expense']], array_map(fn (array $stale) => [$stale['relation']->id, $stale['lost']], collect(Coverage::refunds())->sole()['stale']));
        $expense->categorise($this->category('health.care'));
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));

        // Removed for good: undoing the relation frees the refund, which waits again — whole.
        $expense->delete();
        $relation->undo();
        $this->assertSame([self::CPAM => 7000], $this->waiting());
        $this->assertSame([], collect(Coverage::refunds())->sole()['stale']);
    }

    public function test_a_reconciliation_counts_nothing_twice(): void
    {
        // March on Alice's account: 2 000,00 of salary, 50,00 of groceries, 100,00 at the doctor's, 70,00 from the health insurance.
        $this->line($this->courant, '2026-03-02', 200000, 'VIR SEPA EMPLOYEUR EXEMPLE');
        $this->line($this->courant, '2026-03-06', -5000, 'CARTE EPICERIE DU COIN');
        $expense = $this->line($this->courant, '2026-03-10', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-24', 7000, self::CPAM);
        $end = CarbonImmutable::parse('2026-03-31');
        // Before anybody says what the 70,00 are: 2 070,00 received, 150,00 spent, 1 920,00 of flows; 1 000,00 + 1 920,00 on the account.
        $this->assertSame([[207000, -15000, 192000], 292000], [$this->flows(3), $this->courant->balanceOn($end)]);
        $written = $this->register();

        // Set against the expense, the 70,00 are a refund: no income, 80,00 of expenses. The flows and the balance do not move.
        Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);
        $after = [[200000, -8000, 192000], 292000];
        $this->assertSame($after, [$this->flows(3), $this->courant->balanceOn($end)]);
        // Health: 100,00 - 70,00 = 30,00, on two lines; groceries 50,00; the salary is the only income.
        $this->assertSame(['expense' => [['food', -5000, 1], ['health', -3000, 2]], 'income' => [[null, 200000, 1]]], $this->categories(3));
        $this->assertSame($written, $this->register());

        // Only the category of the refund moved these totals: the relation itself moves none, whatever becomes of it.
        Reimbursement::attach($expense, $refund, 5000);
        $this->assertSame($after, [$this->flows(3), $this->courant->balanceOn($end)]);
        $this->relation($expense, $refund)->undo();
        $this->assertSame($after, [$this->flows(3), $this->courant->balanceOn($end)]);
        Reimbursement::attach($expense, $refund, 7000);
        $this->assertSame($after, [$this->flows(3), $this->courant->balanceOn($end)]);
        // Four lines, as at first; the follow-up is the only place where the two are read together.
        $this->assertSame([4, $written], [DB::table('transactions')->count(), $this->register()]);
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));
    }

    public function test_a_line_dated_after_today_justifies_nothing(): void
    {
        $expense = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        // Lines entered in advance, before the rule of time: written on a past day, then dated straight in the database.
        $later = $this->line($this->courant, '2026-06-01', 4000, self::MUTUAL, 'health.care');
        $planned = $this->line($this->courant, '2026-06-02', -3000, self::PHARMACY);
        DB::table('transactions')->where('id', $later->id)->update(['booked_on' => '2026-06-20']);
        DB::table('transactions')->where('id', $planned->id)->update(['booked_on' => '2026-06-25']);

        // Neither a refund to come nor an expense to come is set against anything.
        $this->assertStringContainsString('datée après aujourd’hui', $this->refusal(fn () => Reimbursement::attach($expense, $later, 4000)));
        $this->assertStringContainsString('datée après aujourd’hui', $this->refusal(fn () => Reimbursement::attach($planned, $refund, 3000)));
        $this->assertSame(0, DB::table('reimbursements')->count());
        // Neither is counted nor listed: one medical expense, 100,00; the only sum that waits is the one already received.
        $this->assertSame([[10000, 0, 10000], [self::CPAM => 7000]], [array_values(array_slice($this->coverage()['totals'], 0, 3)), $this->waiting()]);
        $this->assertNull($this->read($planned));

        // A refund set against the expense, then found dated after today: it justifies nothing until its day.
        Reimbursement::attach($expense, $refund, 7000);
        DB::table('transactions')->where('id', $refund->id)->update(['booked_on' => '2026-06-30']);
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($expense));
        // On its day it counts, without anything being written; so do the lines that were to come.
        $this->travelTo(CarbonImmutable::parse('2026-06-30 09:00'));
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($expense));
        $this->assertSame([[self::MUTUAL => 4000], [3000, 0, 3000, 0, 'none']], [$this->waiting(), $this->read($planned)]);
    }

    public function test_only_a_health_expense_and_a_sum_received_are_set_against_each_other(): void
    {
        $refund = $this->line($this->courant, '2026-03-17', 3000, self::CPAM);
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);

        // An expense that is not classified as health: a purchase the dictionary puts elsewhere, a line nobody classified.
        $groceries = $this->line($this->courant, '2026-03-06', -5000, 'CARTE EPICERIE DU COIN');
        $unknown = $this->line($this->courant, '2026-03-07', -5000, 'CARTE ZZTOP');
        foreach ([$groceries, $unknown] as $line) {
            $this->assertStringContainsString('Classez d’abord cette opération en Santé', $this->refusal(fn () => Reimbursement::attach($line, $refund, 3000)));
        }
        // Money received is no expense, even classified as health; money paid is no refund.
        $this->assertStringContainsString('Seule une dépense', $this->refusal(fn () => Reimbursement::attach($this->line($this->courant, '2026-03-08', 1000, 'Avoir', 'health.care'), $refund, 1000)));
        $this->assertStringContainsString('Un remboursement est une somme reçue', $this->refusal(fn () => Reimbursement::attach($doctor, $groceries, 1000)));
        $this->assertStringContainsString('Un remboursement est une somme reçue', $this->refusal(fn () => Reimbursement::attach($doctor, $this->line($this->courant, '2026-03-09', 0, 'Zéro'), 1)));
        // Neither an adjustment nor the line of a confirmed transfer is a refund received.
        $adjustment = new Transaction(['amount_cents' => 3000, 'booked_on' => '2026-03-18', 'label' => 'Ajustement de test']);
        $adjustment->account_id = $this->courant->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $transferred = $this->line($this->courant, '2026-03-19', 3000, 'Virement reçu');
        Transfer::ofSingleLeg($transferred, confirmed: true);
        foreach ([$adjustment, $transferred] as $line) {
            $this->assertStringContainsString('Un remboursement est une somme reçue', $this->refusal(fn () => Reimbursement::attach($doctor, $line, 3000)));
        }
        // Neither is the expense itself; and a line that was removed is not there.
        $removed = $this->line($this->courant, '2026-03-20', 3000, self::MUTUAL);
        $removed->delete();
        foreach ([$doctor, $removed] as $line) {
            $this->assertStringContainsString('doivent exister et vous être accessibles', $this->refusal(fn () => Reimbursement::attach($doctor, $line, 3000)));
        }
        $this->assertSame([0, null], [DB::table('reimbursements')->count(), $refund->refresh()->category_id]);

        // The category of the expense is archived: the refund cannot take it, and nothing is written — not even the relation.
        $this->category('health.care')->forceFill(['archived_at' => now()])->save();
        $this->assertStringContainsString('La catégorie de cette dépense est archivée', $this->refusal(fn () => Reimbursement::attach($doctor, $refund, 3000)));
        $this->assertSame([0, null, 0], [DB::table('reimbursements')->count(), $refund->refresh()->category_id, DB::table('health_followups')->count()]);
        // Once the purchase is classified as health by a person, it is a medical expense like another.
        $groceries->categorise($this->category('health.pharmacy'));
        Reimbursement::attach($groceries, $refund, 3000);
        $this->assertSame([5000, 3000, 2000, 0, 'partial'], $this->read($groceries));
    }

    public function test_the_accounts_of_an_expense_and_its_refund_follow_the_rule_of_the_owner(): void
    {
        // Two private accounts of one owner.
        $own = $this->line($this->courant, '2026-03-03', -3000, self::DOCTOR);
        $ownRefund = $this->line($this->second, '2026-03-17', 2000, self::CPAM);
        Reimbursement::attach($own, $ownRefund, 2000);
        $this->assertSame([3000, 2000, 1000, 0, 'partial'], $this->read($own));

        // Two joint accounts of one household: any member sets them, and any member corrects what another set.
        $shared = $this->line($this->joint, '2026-04-03', -6000, self::DOCTOR);
        $this->actingAs($this->bob);
        $sharedRefund = $this->line($this->jointBis, '2026-04-17', 4000, self::CPAM);
        $byBob = Reimbursement::attach($shared, $sharedRefund, 4000);
        $this->assertSame([6000, 4000, 2000, 0, 'partial'], $this->read($shared));
        $this->actingAs($this->alice);
        $this->assertSame([6000, 4000, 2000, 0, 'partial'], $this->read($shared));
        $this->travel(2)->minutes();
        $byAlice = Reimbursement::attach($shared, $sharedRefund, 3500);
        $this->assertSame([[$this->bob->id, $this->alice->id], [$this->alice->id, null]], [[$byBob->refresh()->created_by, $byBob->undone_by], [$byAlice->created_by, $byAlice->undone_by]]);
        $this->actingAs($this->bob);
        $this->assertSame([6000, 3500, 2500, 0, 'partial'], $this->read($shared));

        // A joint expense refunded on the private account of a member: by that member, who writes on both.
        $this->actingAs($this->alice);
        $common = $this->line($this->joint, '2026-05-04', -8000, self::PHARMACY);
        $private = $this->line($this->courant, '2026-05-20', 5000, self::MUTUAL);
        Reimbursement::attach($common, $private, 5000);
        $this->assertSame([8000, 5000, 3000, 0, 'partial'], $this->read($common));

        // An expense of a private account refunded on a joint account: not handled, in neutral words, and nothing is written.
        $mine = $this->line($this->courant, '2026-05-06', -3000, self::PHARMACY);
        $onJoint = $this->line($this->joint, '2026-05-22', 3000, 'VIR SEPA AMELI');
        $before = [DB::table('reimbursements')->count(), DB::table('health_followups')->count()];
        $this->assertSame(
            'Ce rapprochement n’est pas pris en charge entre ces deux comptes : une dépense d’un compte privé ne se rapproche pas d’un remboursement reçu sur un compte joint.',
            $this->refusal(fn () => Reimbursement::attach($mine, $onJoint, 3000, HealthPayer::HealthInsurance)),
        );
        $this->assertSame([$before, null, [3000, 0, 3000, 0, 'none']], [[DB::table('reimbursements')->count(), DB::table('health_followups')->count()], $onJoint->refresh()->category_id, $this->read($mine)]);

        // Lines of accounts the person acting does not see are not there, whoever they belong to.
        $this->actingAs($this->bob);
        $bobs = $this->line($this->bobCourant, '2026-05-07', -2000, self::PHARMACY);
        $bobsRefund = $this->line($this->bobCourant, '2026-05-23', 2000, self::CPAM);
        foreach ([[$common, $private], [$mine, $bobsRefund], [$bobs, $private]] as [$expense, $refund]) {
            $this->assertStringContainsString('doivent exister et vous être accessibles', $this->refusal(fn () => Reimbursement::attach($expense, $refund, 1000)));
        }
        $this->actingAs($this->carol);
        $this->assertStringContainsString('doivent exister et vous être accessibles', $this->refusal(fn () => Reimbursement::attach($shared, $sharedRefund, 1000)));
        $this->assertSame($before, [DB::table('reimbursements')->count(), DB::table('health_followups')->count()]);
    }

    public function test_health_is_the_family_of_the_nomenclature_whoever_holds_it_and_whatever_it_is_called(): void
    {
        // A household renames its category and adds a sub-category of its own: both are still health.
        $this->category('health')->forceFill(['name' => 'Soins'])->save();
        $optics = new Category(['name' => 'Optique']);
        $optics->forceFill(['kind' => CategoryKind::Expense, 'parent_id' => $this->category('health')->id, 'household_id' => $this->household->id])->save();
        $glasses = $this->line($this->courant, '2026-03-05', -30000, 'CARTE ZZTOP');
        $this->assertNull($this->read($glasses));
        $glasses->categorise($optics);
        $this->assertSame([30000, 0, 30000, 0, 'none'], $this->read($glasses));
        // A category of another family is not, sub-category or not; neither is a category of income.
        foreach (['leisure.sport', 'finance.insurance', 'work.salary'] as $code) {
            $glasses->categorise($this->category($code));
            $this->assertNull($this->read($glasses), $code);
        }

        // A person without household holds the nomenclature in private: the same follow-up, on their own accounts.
        $this->actingAs($this->admin);
        $alone = Account::factory()->ownedBy($this->admin)->create();
        $paid = $this->line($alone, '2026-05-08', -2000, self::PHARMACY);
        $back = $this->line($alone, '2026-05-24', 1200, self::CPAM);
        $this->assertSame([$this->admin->id, null], [$paid->category?->user_id, $paid->category?->household_id]);
        Reimbursement::attach($paid, $back, 1200);
        // 20,00 - 12,00 = 8,00 left; the refund took the private category of the expense.
        $this->assertSame([[2000, 1200, 800, 0, 'partial'], $paid->category_id], [$this->read($paid), $back->refresh()->category_id]);
        $this->actingAs($this->alice);
        $this->assertNull($this->read($paid));
    }

    public function test_the_premium_of_a_mutual_insurance_is_no_care_and_stays_out_of_the_follow_up(): void
    {
        // 45,00 of premium each month from January to March; 100,00 at the doctor's in March; 70,00 from the health insurance.
        $premiums = array_map(fn (string $day) => $this->line($this->courant, $day, -4500, 'PRLV SEPA MUTUELLE DES LACS'), ['2026-01-05', '2026-02-05', '2026-03-05']);
        $doctor = $this->line($this->courant, '2026-03-10', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-24', 7000, self::CPAM);
        // The dictionary classifies a premium under health, in the sub-category of its own.
        $this->assertSame(['health.insurance', 'dictionary'], [$premiums[0]->category?->code, $premiums[0]->category_source?->value]);
        $first = fn (array $coverage): array => array_values(array_slice($coverage['totals'], 0, 3));

        // The follow-up holds the doctor alone: 100,00 paid and left over the year, whatever went to the insurer.
        $this->assertSame([[self::DOCTOR], ['paid' => 10000, 'refunded' => 0, 'remaining' => 10000, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0]], [array_map(fn (array $row) => $row['line']->label, $this->coverage()['rows']), $this->coverage()['totals']]);
        $this->assertSame([null, null, null], array_map(fn (Transaction $premium) => $this->read($premium), $premiums));
        // January and February paid a premium, and no care.
        foreach ([1, 2] as $month) {
            $this->assertSame([[], [0, 0, 0]], [$this->coverage(Period::month(2026, $month))['rows'], $first($this->coverage(Period::month(2026, $month)))]);
        }
        // The bank side is unchanged: a premium is a health expense of its month — 45,00 in January, 45,00 + 100,00 in March.
        $this->assertSame(['expense' => [['health', -4500, 1]], 'income' => []], $this->categories(1));
        $this->assertSame(['expense' => [['health', -14500, 2]], 'income' => [[null, 7000, 1]]], $this->categories(3));

        // It receives no refund — in words that say why —, takes no note and no end of follow-up; nothing is written.
        $this->assertSame('Une cotisation de mutuelle n’est pas une dépense de soin : elle ne reçoit pas de remboursement.', $this->refusal(fn () => Reimbursement::attach($premiums[2], $refund, 4500)));
        foreach ([fn () => HealthFollowup::expect($premiums[2], 1000), fn () => HealthFollowup::close($premiums[2])] as $write) {
            $this->assertStringContainsString('Seule une dépense de santé se suit ainsi', $this->refusal($write));
        }
        $this->assertSame([0, 0, null], [DB::table('reimbursements')->count(), DB::table('health_followups')->count(), $refund->refresh()->category_id]);
        // It is no candidate either: the 70,00 that wait are proposed for the doctor, the only care paid before them.
        $waiting = collect(Coverage::refunds())->sole();
        $this->assertSame([$refund->id, 1, $doctor->id, 7000], [$waiting['line']->id, $waiting['candidates'], $waiting['proposal']['line']->id, $waiting['proposal']['amount']]);

        // A premium that a person classified by hand is out all the same.
        $byHand = $this->line($this->courant, '2026-03-12', -2000, 'CARTE ZZTOP', 'health.insurance');
        $this->assertSame([null, [10000, 0, 10000]], [$this->read($byHand), $first($this->coverage())]);
        // The doctor is refunded: 30,00 left in the follow-up. The bank side of March: 45,00 + 100,00 + 20,00 - 70,00 = 95,00
        // of health on four lines, and no income.
        $relation = Reimbursement::attach($doctor, $refund, 7000);
        $this->assertSame([[10000, 7000, 3000], ['expense' => [['health', -9500, 4]], 'income' => []]], [$first($this->coverage()), $this->categories(3)]);
        // Care classified as a premium afterwards leaves the follow-up like any expense classified elsewhere: its
        // relation counts nowhere and shows on the refund; back in care, it counts again.
        $doctor->categorise($this->category('health.insurance'));
        $this->assertSame([null, [0, 0, 0], [[$relation->id, 'expense']]], [$this->read($doctor), $first($this->coverage()), array_map(fn (array $stale) => [$stale['relation']->id, $stale['lost']], collect(Coverage::refunds())->sole()['stale'])]);
        $doctor->categorise($this->category('health.care'));
        $this->assertSame([[10000, 7000, 3000, 0, 'partial'], []], [$this->read($doctor), Coverage::refunds()]);
    }

    public function test_a_refund_classified_elsewhere_by_a_person_counts_as_a_refund_no_longer(): void
    {
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        $relation = Reimbursement::attach($doctor, $refund, 7000, HealthPayer::HealthInsurance);
        // 100,00 - 70,00 = 30,00 left. March: no income, 30,00 of expenses.
        $this->assertSame([[10000, 7000, 3000, 0, 'partial'], [0, -3000, -3000]], [$this->read($doctor), $this->flows(3)]);

        // A person says the 70,00 were an allowance after all: income of March, hence a refund of nothing — 100,00 are left.
        $refund->categorise($this->category('benefits'));
        $this->assertSame([[10000, 0, 10000, 0, 'none'], [7000, -10000, -3000]], [$this->read($doctor), $this->flows(3)]);
        $this->assertSame(['expense' => [['health', -10000, 1]], 'income' => [['benefits', 7000, 1]]], $this->categories(3));
        // The relation holds, counts nowhere, and still takes its part of the sum: said on the expense and on the sum, until it is undone.
        $this->assertSame([[7000, false]], array_map(fn (array $entry) => [$entry['relation']->amount_cents, $entry['counts']], Coverage::relations($doctor)));
        $held = collect(Coverage::refunds())->sole();
        $this->assertSame([$refund->id, 0, 'other', false, [[$relation->id, 'refund']]], [$held['line']->id, $held['available'], $held['classified'], $held['pending'], array_map(fn (array $stale) => [$stale['relation']->id, $stale['lost']], $held['stale'])]);
        $this->assertSame(7000, Reimbursement::consumed($refund->id));
        $this->assertStringContainsString('défaites d’abord ces rapprochements', $this->refusal(fn () => $refund->fresh()->update(['amount_cents' => 6000])));

        // Classified as health again, it counts again: 30,00 left, no income.
        $refund->categorise($this->category('health.care'));
        $this->assertSame([[10000, 7000, 3000, 0, 'partial'], [0, -3000, -3000], []], [$this->read($doctor), $this->flows(3), Coverage::refunds()]);

        // Classified elsewhere once more. Meanwhile the mutual insurance pays 60,00 back: 40,00 are left of the doctor.
        $refund->categorise($this->category('benefits'));
        $mutual = $this->line($this->courant, '2026-03-20', 6000, self::MUTUAL);
        Reimbursement::attach($doctor, $mutual, 6000, HealthPayer::Mutual);
        $this->assertSame([10000, 6000, 4000, 0, 'partial'], $this->read($doctor));
        // Set against the doctor again, the first sum is a refund again — for what is left of the expense, and no more:
        // the 70,00 that no longer counted are not taken for a part of it.
        $this->assertStringContainsString('Le reste à charge de cette dépense est de '.$this->euros('40,00'), $this->refusal(fn () => Reimbursement::attach($doctor, $refund, 7000)));
        $this->travel(2)->minutes();
        Reimbursement::attach($doctor, $refund, 4000);
        // 60,00 + 40,00 = 100,00: nothing is left. The sum is classified as health again, by hand; 70,00 - 40,00 = 30,00 of it wait.
        $this->assertSame([[10000, 10000, 0, 0, 'full'], [$doctor->category_id, 'manual'], [self::CPAM => 3000]], [$this->read($doctor), [$refund->refresh()->category_id, $refund->category_source?->value], $this->waiting()]);
        // March: no income; - 100,00 + 70,00 + 60,00 = 30,00 more received for health than was paid.
        $this->assertSame([0, 3000, 3000], $this->flows(3));

        // Undone while it is classified elsewhere, the relation frees the sum: it waits whole, since a person named its payer.
        $refund->categorise($this->category('benefits'));
        $this->relation($doctor, $refund)->undo();
        $freed = collect(Coverage::refunds())->sole();
        $this->assertSame([$refund->id, 7000, 'other', true, []], [$freed['line']->id, $freed['available'], $freed['classified'], $freed['pending'], $freed['stale']]);
        $this->assertSame([[10000, 6000, 4000, 0, 'partial'], [7000, -4000, 3000]], [$this->read($doctor), $this->flows(3)]);
    }

    public function test_a_refund_set_against_an_expense_keeps_its_category_whatever_is_chosen_for_another_line(): void
    {
        // 100,00 at the doctor's in March, 40,00 at the pharmacy in April; three transfers of one label from the health
        // insurance that nobody classified: 70,00 in March, 20,00 in April, 900,00 in May.
        $doctor = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $pharmacy = $this->line($this->courant, '2026-04-07', -4000, self::PHARMACY);
        $received = [$this->line($this->courant, '2026-03-17', 7000, self::CPAM), $this->line($this->courant, '2026-04-14', 2000, self::CPAM), $this->line($this->courant, '2026-05-12', 90000, self::CPAM)];
        [$first, $second, $third] = $received;
        $read = fn (): array => array_map(fn (Transaction $line) => $line->refresh()->category_source?->value.' '.$line->category?->code, $received);
        $this->assertSame([' ', ' ', ' '], $read());

        // The first is set against the doctor: a person says what it is, and the two others of the same label follow (R-18).
        $this->assertSame(2, Reimbursement::attach($doctor, $first, 7000, HealthPayer::HealthInsurance)->followed);
        $this->assertSame(['manual health.care', 'learned health.care', 'learned health.care'], $read());
        // The second is set against the pharmacy: what it had only learned becomes a choice made by hand, with its version —
        // and so does what the dictionary alone had said of the pharmacy. Nobody is left to follow either of them.
        $this->assertSame(0, Reimbursement::attach($pharmacy, $second, 2000)->followed);
        $this->assertSame(['manual health.care', 'manual health.care', 'learned health.care'], $read());
        $sources = fn (Transaction $line): array => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->get()->map(fn (object $version) => [$version->category_source, $version->user_id])->all();
        $this->assertSame([[null, $this->alice->id], ['learned', $this->alice->id], ['manual', $this->alice->id]], $sources($second));
        $this->assertSame([['dictionary', $this->alice->id], ['manual', $this->alice->id]], $sources($pharmacy));
        $this->assertSame(['manual', 'health.pharmacy'], [$pharmacy->refresh()->category_source?->value, $pharmacy->category?->code]);
        // April: 40,00 paid and 20,00 back — 20,00 of expenses, no income. May: 900,00 back, no income either.
        $this->assertSame([[0, -2000, -2000], [0, 90000, 90000]], [$this->flows(4), $this->flows(5)]);

        // A person then says that the 900,00 of May were an allowance. The choices made by hand for this label now name two
        // categories: nothing is learned from them any more. The second, of which that person said nothing, stays a refund.
        $third->categorise($this->category('benefits'));
        $this->assertSame(['manual health.care', 'manual health.care', 'manual benefits'], $read());
        // 40,00 − 20,00 = 20,00 are left of the pharmacy; April is what it was; the 900,00 are income of May.
        $this->assertSame([[4000, 2000, 2000, 0, 'partial'], [0, -2000, -2000], [90000, 0, 90000]], [$this->read($pharmacy), $this->flows(4), $this->flows(5)]);
        // No relation stopped counting, and nothing waits: both refunds are set whole, and the allowance is none.
        $this->assertSame([], Coverage::refunds());
        // What comes next under that label is classified by nobody: it waits, as income, until a person says what it is.
        $this->assertNull($this->line($this->courant, '2026-06-02', 1500, self::CPAM)->category_id);

        // Set again for another amount, the two lines already carry a choice made by hand: nothing of them is written.
        $this->assertNull(Reimbursement::attach($pharmacy, $second, 1500)->followed);
        $this->assertCount(3, $sources($second));
    }

    public function test_an_expense_a_refund_is_set_against_keeps_its_category_whatever_is_chosen_for_another_line(): void
    {
        // Two purchases at one pharmacy, which the dictionary classifies as health: 40,00 in March, 15,00 in April.
        $pharmacy = $this->line($this->courant, '2026-03-10', -4000, self::PHARMACY);
        $other = $this->line($this->courant, '2026-04-02', -1500, self::PHARMACY);
        $refund = $this->line($this->courant, '2026-03-24', 2500, self::MUTUAL);
        $read = fn (): array => array_map(fn (Transaction $line) => $line->refresh()->category_source?->value.' '.$line->category?->code, [$pharmacy, $other, $refund]);
        $this->assertSame(['dictionary health.pharmacy', 'dictionary health.pharmacy', ' '], $read());

        // 25,00 from the mutual insurance are set against the first purchase. The category the dictionary gave it becomes a
        // choice made by hand, which the other purchase now follows: one line followed.
        $this->assertSame(1, Reimbursement::attach($pharmacy, $refund, 2500, HealthPayer::Mutual)->followed);
        $this->assertSame(['manual health.pharmacy', 'learned health.pharmacy', 'manual health.pharmacy'], $read());
        $this->assertSame([['dictionary', $this->alice->id], ['manual', $this->alice->id]], DB::table('transaction_versions')->where('transaction_id', $pharmacy->id)->orderBy('id')->get()->map(fn (object $version) => [$version->category_source, $version->user_id])->all());
        // 40,00 + 15,00 = 55,00 paid, 25,00 refunded, 30,00 left.
        $this->assertSame([5500, 2500, 3000], array_values(array_slice($this->coverage()['totals'], 0, 3)));

        // The purchase of April was no care, a person says: groceries. The purchase a refund is set against stays what it
        // is — a medical expense, in the follow-up with its refund: 40,00 − 25,00 = 15,00 left.
        $other->categorise($this->category('food.groceries'));
        $this->assertSame(['manual health.pharmacy', 'manual food.groceries', 'manual health.pharmacy'], $read());
        $this->assertSame([[4000, 2500, 1500, 0, 'partial'], null], [$this->read($pharmacy), $this->read($other)]);
        $this->assertSame([[4000, 2500, 1500], []], [array_values(array_slice($this->coverage()['totals'], 0, 3)), Coverage::refunds()]);

        // A refund that is in a category of health expenses out of service cannot be made a choice: refused, nothing written.
        $doctor = $this->line($this->courant, '2026-05-05', -3000, self::DOCTOR);
        $taught = $this->line($this->courant, '2026-05-20', 1000, self::MUTUAL);
        $this->assertSame('learned health.pharmacy', $taught->category_source?->value.' '.$taught->category?->code);
        $this->category('health.pharmacy')->forceFill(['archived_at' => now()])->save();
        $this->assertStringContainsString('La catégorie de ce remboursement est archivée', $this->refusal(fn () => Reimbursement::attach($doctor, $taught, 1000)));
        $this->assertSame([1, 'learned', 'dictionary'], [DB::table('reimbursements')->count(), $taught->refresh()->category_source?->value, $doctor->refresh()->category_source?->value]);
    }

    public function test_what_is_expected_is_a_note_and_a_follow_up_ends_and_opens_again(): void
    {
        // 100,00 paid, 70,00 refunded: 30,00 left.
        $expense = $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $refund = $this->line($this->courant, '2026-03-17', 7000, self::CPAM);
        Reimbursement::attach($expense, $refund, 7000, HealthPayer::HealthInsurance);
        $other = $this->line($this->courant, '2026-03-12', -2000, self::PHARMACY);
        $groceries = $this->line($this->courant, '2026-03-06', -5000, 'CARTE EPICERIE DU COIN');
        $flows = $this->flows(3);
        $written = $this->register();
        $expected = fn (): array => array_values(array_slice($this->coverage()['totals'], 4, 3));

        // A person notes that 50,00 are still expected for the doctor, and 12,00 for the pharmacy. What is expected
        // never exceeds what is left of an expense: 30,00 + 12,00 = 42,00.
        HealthFollowup::expect($expense, 5000);
        HealthFollowup::expect($other, 1200);
        $this->assertSame([self::PHARMACY => 1200, self::DOCTOR => 5000], collect($this->coverage()['rows'])->mapWithKeys(fn (array $row) => [$row['line']->label => $row['expected']])->all());
        $this->assertSame([4200, 0, 0], $expected());
        // A note: no line, no income, no flow.
        $this->assertSame([$flows, $written], [$this->flows(3), $this->register()]);

        // The follow-up of the doctor ends while 30,00 are left: nothing more is expected for it, and that is what it cost.
        $closed = HealthFollowup::close($expense);
        $this->assertSame([$this->alice->id, [10000, 7000, 3000, 0, 'closed'], [1200, 1, 3000]], [$closed->closed_by, $this->read($expense), $expected()]);
        // Opened again, the note is still there.
        HealthFollowup::reopen($expense);
        $this->assertSame([[10000, 7000, 3000, 0, 'partial'], [4200, 0, 0]], [$this->read($expense), $expected()]);
        // Taken back.
        HealthFollowup::expect($expense, null);
        $this->assertSame([1200, 0, 0], $expected());
        $this->assertSame($this->alice->id, HealthFollowup::query()->findOrFail($expense->id)->updated_by);

        // Only a positive amount, and only for a medical expense; a payer only for a sum received.
        $this->assertSame('Un remboursement attendu est un montant positif, ou rien.', $this->refusal(fn () => HealthFollowup::expect($expense, -1)));
        foreach ([fn () => HealthFollowup::expect($refund, 100), fn () => HealthFollowup::close($refund), fn () => HealthFollowup::reopen($groceries)] as $write) {
            $this->assertStringContainsString('Seule une dépense de santé se suit ainsi', $this->refusal($write));
        }
        $this->assertStringContainsString('Un organisme se donne à une somme reçue', $this->refusal(fn () => HealthFollowup::paidBy($expense, HealthPayer::Other)));
        $this->assertSame(HealthPayer::Other, HealthFollowup::paidBy($refund, HealthPayer::Other)->payer);
        $this->assertNull(HealthFollowup::paidBy($refund, null)->payer);
        // Still nothing in the register.
        $this->assertSame($written, $this->register());
    }

    public function test_the_payer_of_a_refund_is_guessed_from_its_label_and_never_more_than_guessed(): void
    {
        $guesses = [
            'CPAM DU RHONE' => HealthPayer::HealthInsurance, 'AMELI' => HealthPayer::HealthInsurance, 'ASSURANCE MALADIE PARIS' => HealthPayer::HealthInsurance,
            'CNAM' => HealthPayer::HealthInsurance, 'MSA ARDECHE' => HealthPayer::HealthInsurance,
            'MUTUELLE DES LACS' => HealthPayer::Mutual, 'HARMONIE MUTUELLE' => HealthPayer::Mutual, 'MGEN' => HealthPayer::Mutual, 'HARMONIE' => HealthPayer::Mutual,
            // Whole words only, and anything else is another body — a bank whose name holds "MUTUEL" among them.
            'CPAMELA' => HealthPayer::Other, 'MUTUELLEMENT' => HealthPayer::Other, 'CREDIT MUTUEL' => HealthPayer::Other, 'GROUPE MUTUEL' => HealthPayer::Other,
            'REMBOURSEMENT DIVERS' => HealthPayer::Other, '' => HealthPayer::Other,
        ];
        foreach ($guesses as $key => $payer) {
            $this->assertSame($payer, HealthPayer::guess($key), "« {$key} »");
        }
        $this->assertSame(['Assurance maladie', 'Mutuelle', 'Autre organisme'], array_map(fn (HealthPayer $payer) => $payer->label(), HealthPayer::cases()));
        // Every word looked for names one of the two kinds of payers, and "MUTUEL" alone is none of them.
        $this->assertSame(['CPAM', 'AMELI', 'ASSURANCE MALADIE', 'CNAM', 'MSA', 'MUTUELLE', 'MGEN', 'HARMONIE'], HealthPayer::words());
        foreach (HealthPayer::words() as $word) {
            $this->assertNotSame(HealthPayer::Other, HealthPayer::guess($word));
        }
    }
}
