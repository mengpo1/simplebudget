<?php

namespace Tests\Feature\Health;

use App\Health\Coverage;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;

/**
 * How the health page is laid out (UX-07, DESIGN.md §10.7): the refunds that wait come first, those a click attaches at
 * their head; a long list shows its first rows and the others on demand, and the expense that is open is always shown.
 * Nothing shown changes a figure: the totals count every expense, listed or not.
 */
class HealthLayoutTest extends HealthCase
{
    private const DOCTOR = 'CARTE DOCTEUR MARTIN';

    private const CPAM = 'VIR CPAM REMBOURSEMENT';

    public function test_the_refunds_that_wait_come_before_the_period_and_the_expenses(): void
    {
        $this->line($this->courant, '2026-03-03', -10000, self::DOCTOR);
        $this->line($this->courant, '2026-03-17', 7000, self::CPAM, 'health.care');

        $this->page($this->alice)
            ->assertSeeInOrder(['Remboursements à associer', '1 en attente', self::CPAM, 'Associer '.$this->euros('70,00'), 'Période et comptes', 'Dépenses de santé payées', $this->euros('100,00'), 'Dépenses de santé', self::DOCTOR]);
    }

    public function test_a_refund_a_click_attaches_comes_first(): void
    {
        // Three refunds wait: the most recent is compatible with several expenses, the oldest with one only.
        $this->line($this->courant, '2026-05-02', -3000, 'CARTE DOCTEUR A');
        $this->line($this->courant, '2026-05-03', -4000, 'CARTE DOCTEUR B');
        $this->line($this->courant, '2026-01-10', -2500, 'CARTE DOCTEUR C');
        $this->line($this->courant, '2026-01-20', 1000, 'VIR CPAM JANVIER', 'health.care');
        $this->line($this->courant, '2026-05-20', 1000, 'VIR CPAM MAI', 'health.care');

        $this->page($this->alice)->assertSeeInOrder(['VIR CPAM JANVIER', 'Associer '.$this->euros('10,00'), 'VIR CPAM MAI', 'dépenses compatibles : à choisir']);
    }

    public function test_a_long_list_shows_its_first_rows_and_the_rest_on_demand(): void
    {
        // Twelve expenses of the same day, and seven refunds: the totals count them all.
        foreach (range(1, 12) as $week) {
            $this->line($this->courant, '2026-03-02', -1000, sprintf('CARTE DOCTEUR %02d', $week));
        }
        foreach (range(1, 7) as $refund) {
            $this->line($this->courant, sprintf('2026-04-%02d', $refund), 100, sprintf('VIR CPAM %02d', $refund), 'health.care');
        }

        $page = $this->page($this->alice)
            ->assertSeeInOrder(['Dépenses de santé payées', $this->euros('120,00'), '12 dépense(s)'])
            ->assertSee('Afficher les 2 dépenses plus anciennes')->assertSee('Afficher les 2 autres remboursements à associer');
        $this->assertSame(10, substr_count($page->html(), 'wire:key="expense-'));
        $this->assertSame(5, substr_count($page->html(), 'wire:key="refund-'));

        $page->set('allExpenses', true)->assertDontSee('dépenses plus anciennes');
        $this->assertSame(12, substr_count($page->html(), 'wire:key="expense-'));
        $page->set('allRefunds', true)->assertDontSee('autres remboursements à associer');
        $this->assertSame(7, substr_count($page->html(), 'wire:key="refund-'));
    }

    public function test_the_expense_that_is_open_is_shown_even_further_down(): void
    {
        foreach (range(1, 11) as $day) {
            $last = $this->line($this->courant, sprintf('2026-02-%02d', 28 - $day), -1000, sprintf('CARTE DOCTEUR %02d', $day));
        }

        // The oldest is the eleventh row: opened, the whole list is shown, and its detail with it.
        $this->page($this->alice, ['detail' => $last->id])
            ->assertSee('Remboursements de « CARTE DOCTEUR 11 »')->assertDontSee('dépenses plus anciennes');
    }

    public function test_the_page_names_no_line_of_another_member_s_private_account(): void
    {
        $this->line($this->bobCourant, '2026-03-03', -10000, 'CARTE DOCTEUR BOB');
        $this->line($this->bobCourant, '2026-03-17', 7000, 'VIR CPAM BOB', 'health.care');

        $this->page($this->alice)->assertDontSee('DOCTEUR BOB')->assertDontSee('CPAM BOB')->assertDontSee('en attente')
            ->assertSee('Aucun remboursement n\'attend.', false);
    }

    /**
     * A refund whose imputation no longer holds: its expense, attached in full, is then classified out of health — the
     * imputation counts nowhere, and the refund carries the warning until it is undone.
     */
    private function heldByAGoneExpense(string $on, int $cents, string $label): Reimbursement
    {
        $expense = $this->line($this->courant, $on, -$cents, 'CARTE SOIN '.$label, 'health.care');
        $refund = $this->line($this->courant, $on, $cents, $label, 'health.care');
        $relation = Reimbursement::attach($expense, $refund, $cents);
        $expense->categorise($this->category('food.groceries'));

        return $relation;
    }

    /** A refund received before any medical expense of the test: no expense can be proposed for it. */
    private function unmatched(string $on, string $label): Transaction
    {
        return $this->line($this->courant, $on, 90000, $label, 'health.care');
    }

    /** @return list<string> the refunds listed, in order */
    private function listedRefunds(string $html): array
    {
        preg_match_all('/wire:key="refund-([^"]+)"/', $html, $keys);

        return array_map(fn (string $id) => Transaction::query()->findOrFail($id)->label, $keys[1]);
    }

    public function test_a_short_list_of_refunds_is_shown_whole(): void
    {
        foreach (['VIR CPAM UN', 'VIR CPAM DEUX', 'VIR CPAM TROIS'] as $at => $label) {
            $this->unmatched(sprintf('2026-04-%02d', $at + 1), $label);
        }

        $page = $this->page($this->alice)->assertSee('3 en attente')->assertDontSee('autres remboursements à associer');
        $this->assertSame(['VIR CPAM TROIS', 'VIR CPAM DEUX', 'VIR CPAM UN'], $this->listedRefunds($page->html()));
    }

    public function test_every_imputation_that_no_longer_holds_is_shown_however_many(): void
    {
        // Seven imputations to undo and three ordinary refunds: five is no ceiling for a warning — the seven are shown,
        // and the three others are one click away, counted exactly.
        foreach (range(1, 7) as $at) {
            $this->heldByAGoneExpense(sprintf('2026-03-%02d', $at), 1000 + $at, sprintf('VIR MUTUELLE %02d', $at));
        }
        foreach (range(1, 3) as $at) {
            $this->unmatched(sprintf('2026-05-%02d', $at), sprintf('VIR CPAM %02d', $at));
        }

        $page = $this->page($this->alice)->assertSee('3 en attente')->assertSee('Afficher les 3 autres remboursements à associer');
        $this->assertSame(['VIR MUTUELLE 07', 'VIR MUTUELLE 06', 'VIR MUTUELLE 05', 'VIR MUTUELLE 04', 'VIR MUTUELLE 03', 'VIR MUTUELLE 02', 'VIR MUTUELLE 01'], $this->listedRefunds($page->html()));
        $this->assertSame(7, substr_count($page->html(), 'dissocier pour libérer'));

        $page->set('allRefunds', true)->assertDontSee('autres remboursements à associer');
        $this->assertSame(10, substr_count($page->html(), 'wire:key="refund-'));
    }

    public function test_more_than_five_ordinary_refunds_show_five_then_the_rest(): void
    {
        foreach (range(1, 8) as $at) {
            $this->unmatched(sprintf('2026-05-%02d', $at), sprintf('VIR CPAM %02d', $at));
        }

        $page = $this->page($this->alice)->assertSee('8 en attente')->assertSee('Afficher les 3 autres remboursements à associer');
        $this->assertSame(['VIR CPAM 08', 'VIR CPAM 07', 'VIR CPAM 06', 'VIR CPAM 05', 'VIR CPAM 04'], $this->listedRefunds($page->html()));
    }

    public function test_a_mixed_list_puts_what_to_undo_then_what_to_attach_first_and_follows_each_decision(): void
    {
        // Two imputations to undo, two refunds a click attaches (the one expense paid before each), four ordinary ones,
        // received in January, before any medical expense.
        $gone = $this->heldByAGoneExpense('2026-02-02', 2000, 'VIR MUTUELLE A');
        $this->heldByAGoneExpense('2026-02-03', 3000, 'VIR MUTUELLE B');
        $this->line($this->courant, '2026-04-01', -1234, 'CARTE DOCTEUR P');
        $this->line($this->courant, '2026-04-02', 1234, 'VIR CPAM P', 'health.care');
        $this->line($this->courant, '2026-04-03', -4321, 'CARTE DOCTEUR Q');
        $this->line($this->courant, '2026-04-04', 4321, 'VIR CPAM Q', 'health.care');
        foreach (range(1, 4) as $at) {
            $this->unmatched(sprintf('2026-01-%02d', $at), sprintf('VIR CPAM %02d', $at));
        }
        $totals = $this->coverage()['totals'];

        $page = $this->page($this->alice)->assertSee('6 en attente')->assertSee('Afficher les 3 autres remboursements à associer');
        $this->assertSame(['VIR MUTUELLE B', 'VIR MUTUELLE A', 'VIR CPAM Q', 'VIR CPAM P', 'VIR CPAM 04'], $this->listedRefunds($page->html()));
        $page->assertSeeInOrder(['VIR CPAM Q', 'Associer '.$this->euros('43,21'), 'VIR CPAM P', 'Associer '.$this->euros('12,34')]);

        // Attached from the list: the refund leaves it, the next ordinary one takes its place, the count follows.
        $page->call('attach', Transaction::query()->where('label', 'CARTE DOCTEUR Q')->sole()->id, Transaction::query()->where('label', 'VIR CPAM Q')->sole()->id, '43,21')->assertHasNoErrors()
            ->assertSee('5 en attente')->assertSee('Afficher les 2 autres remboursements à associer');
        $this->assertSame(['VIR MUTUELLE B', 'VIR MUTUELLE A', 'VIR CPAM P', 'VIR CPAM 04', 'VIR CPAM 03'], $this->listedRefunds($page->html()));

        // An imputation undone: its refund is free again, whole — an ordinary refund now, in its place by date.
        $page->call('undo', $gone->id)->assertHasNoErrors()->assertSee('6 en attente');
        $this->assertSame(['VIR MUTUELLE B', 'VIR CPAM P', 'VIR MUTUELLE A', 'VIR CPAM 04', 'VIR CPAM 03'], $this->listedRefunds($page->html()));
        $this->assertSame(1, substr_count($page->html(), 'dissocier pour libérer'));

        // What is shown changes no figure: only the attachment of 43,21 moved the totals.
        $after = $this->coverage()['totals'];
        $this->assertSame([$totals['paid'], $totals['refunded'] + 4321, $totals['remaining'] - 4321], [$after['paid'], $after['refunded'], $after['remaining']]);
    }

    public function test_the_imputations_to_undo_of_another_member_s_private_account_are_not_shown(): void
    {
        $this->actingAs($this->bob);
        $expense = $this->line($this->bobCourant, '2026-03-03', -5000, 'CARTE SOIN BOB', 'health.care');
        $refund = $this->line($this->bobCourant, '2026-03-04', 5000, 'VIR MUTUELLE BOB', 'health.care');
        Reimbursement::attach($expense, $refund, 5000);
        $expense->categorise($this->category('food.groceries'));

        $this->page($this->bob)->assertSee('VIR MUTUELLE BOB')->assertSee('dissocier pour libérer');
        $this->actingAs($this->alice);
        $this->page($this->alice)->assertDontSee('MUTUELLE BOB')->assertDontSee('SOIN BOB')->assertDontSee('dissocier pour libérer')
            ->assertSee('Aucun remboursement n\'attend.', false);
    }

    public function test_an_expense_whose_refund_counts_nowhere_says_so_on_its_row_however_far_down(): void
    {
        // Twelve expenses: the oldest was refunded in full by a refund removed since. Its detail says « remboursement non pris en compte »; its
        // row says it too, and is shown with the first ten, the eleventh one click away. The totals stay what they were.
        foreach (range(1, 11) as $day) {
            $this->line($this->courant, sprintf('2026-03-%02d', 10 + $day), -1000, sprintf('CARTE DOCTEUR %02d', $day));
        }
        $oldest = $this->line($this->courant, '2026-03-01', -2500, 'CARTE DOCTEUR ANCIEN');
        $refund = $this->line($this->courant, '2026-03-05', 2500, 'VIR CPAM ANCIEN', 'health.care');
        Reimbursement::attach($oldest, $refund, 2500);
        $before = $this->coverage()['totals'];
        $refund->delete();
        $totals = $this->coverage()['totals'];

        $page = $this->page($this->alice)->assertSee('Afficher les 1 dépenses plus anciennes')
            ->assertDontSee('CARTE DOCTEUR 01')->assertSeeInOrder(['CARTE DOCTEUR 02', 'CARTE DOCTEUR ANCIEN', 'non remboursée', '1 remboursement(s) non pris en compte : voir « Associer ou dissocier »']);
        $this->assertSame(11, substr_count($page->html(), 'wire:key="expense-'));
        $this->assertSame(1, substr_count($page->html(), 'remboursement(s) non pris en compte'));
        $page->call('open', $oldest->id)->assertSeeInOrder(['Remboursements de « CARTE DOCTEUR ANCIEN »', 'VIR CPAM ANCIEN', 'non pris en compte — dissocier pour libérer', 'Supprimé, daté dans le futur']);
        $this->assertSame([1, 0, 'none'], [$this->row($oldest)['uncounted'], $this->row($oldest)['refunded'], $this->row($oldest)['state']]);
        $this->assertSame([13500, 2500, 11000], [$before['paid'], $before['refunded'], $before['remaining']]);
        $this->assertSame([13500, 0, 13500], [$totals['paid'], $totals['refunded'], $totals['remaining']]);

        // Back, the refund counts again: the row says nothing more, and the two oldest are one click away.
        $refund->restore();
        $page = $this->page($this->alice)->assertDontSee('remboursement(s) non pris en compte')->assertSee('Afficher les 2 dépenses plus anciennes');
        $this->assertSame(10, substr_count($page->html(), 'wire:key="expense-'));
        $this->assertSame(0, $this->row($oldest)['uncounted']);
    }

    public function test_an_imputation_undone_or_out_of_reach_is_not_said_uncounted(): void
    {
        // Classified out of health, the refund counts nowhere: said on the row. The relation undone: nothing more to say.
        $expense = $this->line($this->courant, '2026-03-03', -4000, 'CARTE DOCTEUR ALICE');
        $refund = $this->line($this->courant, '2026-03-10', 4000, 'VIR CPAM ALICE', 'health.care');
        $relation = Reimbursement::attach($expense, $refund, 4000);
        $refund->categorise($this->category('food.groceries'));
        $this->assertSame(1, $this->row($expense)['uncounted']);
        $relation->undo();
        $this->assertSame(0, $this->row($expense)['uncounted']);

        // Found dated after today, or taken into a confirmed transfer, a refund counts nowhere either: said on the row.
        $later = $this->line($this->courant, '2026-03-04', -3000, 'CARTE DOCTEUR PLUS TARD');
        $toCome = $this->line($this->courant, '2026-03-11', 3000, 'VIR CPAM PLUS TARD', 'health.care');
        $toComeRelation = Reimbursement::attach($later, $toCome, 3000);
        $this->assertSame([0, 3000], [$this->row($later)['uncounted'], $this->row($later)['refunded']]);
        DB::table('transactions')->where('id', $toCome->id)->update(['booked_on' => '2026-06-30']);
        $this->assertSame([1, 0], [$this->row($later)['uncounted'], $this->row($later)['refunded']]);
        $this->page($this->alice)->call('open', $later->id)->assertSeeInOrder(['non pris en compte — dissocier pour libérer', 'Supprimé, daté dans le futur']);
        $transferred = $this->line($this->courant, '2026-03-05', -2000, 'CARTE DOCTEUR VIREMENT');
        $received = $this->line($this->courant, '2026-03-12', 2000, 'VIR CPAM VIREMENT', 'health.care');
        $receivedRelation = Reimbursement::attach($transferred, $received, 2000);
        // A transfer only supposed leaves the line ordinary: the refund still counts. Confirmed, it counts nowhere.
        $supposed = Transfer::ofSingleLeg($received, confirmed: false);
        $this->assertSame([0, 2000], [$this->row($transferred)['uncounted'], $this->row($transferred)['refunded']]);
        $supposed->confirm();
        $this->assertSame([1, 0], [$this->row($transferred)['uncounted'], $this->row($transferred)['refunded']]);
        $toComeRelation->undo();
        $receivedRelation->undo();

        // A joint expense, refunded on Bob's private account by Bob, the refund then removed by Bob: Bob is told; Alice
        // sees neither the refund nor the relation, and nothing on the row tells her of it; Carol sees nothing at all.
        // Before the removal, the refund counts for Bob, and Alice's row says nothing either way.
        $joint = $this->line($this->joint, '2026-04-02', -6000, 'CARTE DOCTEUR COMMUN');
        $this->actingAs($this->bob);
        $private = $this->line($this->bobCourant, '2026-04-09', 6000, 'VIR MUTUELLE BOB', 'health.care');
        Reimbursement::attach($joint, $private, 6000);
        $this->assertSame([0, 6000], [$this->row($joint)['uncounted'], $this->row($joint)['refunded']]);
        $this->actingAs($this->alice);
        $this->assertSame([0, 0], [$this->row($joint)['uncounted'], $this->row($joint)['refunded']]);
        $this->actingAs($this->bob);
        $private->delete();
        $this->assertSame(1, $this->row($joint)['uncounted']);
        $this->page($this->bob)->assertSeeInOrder(['CARTE DOCTEUR COMMUN', '1 remboursement(s) non pris en compte']);

        $this->actingAs($this->alice);
        $this->assertSame(0, $this->row($joint)['uncounted']);
        $this->page($this->alice)->assertSee('CARTE DOCTEUR COMMUN')->assertDontSee('remboursement(s) non pris en compte')->assertDontSee('MUTUELLE BOB');
        $this->actingAs($this->carol);
        $this->assertNull($this->row($joint));
        $this->assertSame([], Coverage::uncounted(Transaction::query()->withoutGlobalScopes())->all());
    }

    /** @return array<string, mixed>|null the row of an expense, as the current user reads it */
    private function row(Transaction $expense): ?array
    {
        return collect($this->coverage()['rows'])->first(fn (array $row) => $row['line']->id === $expense->id);
    }
}
