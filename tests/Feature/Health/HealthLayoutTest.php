<?php

namespace Tests\Feature\Health;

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
            ->assertSeeInOrder(['Remboursements à rattacher', '1 en attente', self::CPAM, 'Rattacher '.$this->euros('70,00'), 'Période et comptes', 'Dépenses de santé payées', $this->euros('100,00'), 'Dépenses de santé', self::DOCTOR]);
    }

    public function test_a_refund_a_click_attaches_comes_first(): void
    {
        // Three refunds wait: the most recent is compatible with several expenses, the oldest with one only.
        $this->line($this->courant, '2026-05-02', -3000, 'CARTE DOCTEUR A');
        $this->line($this->courant, '2026-05-03', -4000, 'CARTE DOCTEUR B');
        $this->line($this->courant, '2026-01-10', -2500, 'CARTE DOCTEUR C');
        $this->line($this->courant, '2026-01-20', 1000, 'VIR CPAM JANVIER', 'health.care');
        $this->line($this->courant, '2026-05-20', 1000, 'VIR CPAM MAI', 'health.care');

        $this->page($this->alice)->assertSeeInOrder(['VIR CPAM JANVIER', 'Rattacher '.$this->euros('10,00'), 'VIR CPAM MAI', 'dépenses compatibles : à choisir']);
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
            ->assertSee('Afficher les 2 dépenses plus anciennes')->assertSee('Afficher les 2 autres remboursements à rattacher');
        $this->assertSame(10, substr_count($page->html(), 'wire:key="expense-'));
        $this->assertSame(5, substr_count($page->html(), 'wire:key="refund-'));

        $page->set('allExpenses', true)->assertDontSee('dépenses plus anciennes');
        $this->assertSame(12, substr_count($page->html(), 'wire:key="expense-'));
        $page->set('allRefunds', true)->assertDontSee('autres remboursements à rattacher');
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
}
