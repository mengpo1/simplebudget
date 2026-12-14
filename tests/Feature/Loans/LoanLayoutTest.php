<?php

namespace Tests\Feature\Loans;

/**
 * How the loans page is laid out (UX-07, DESIGN.md §10.7): the loans with instalments due and not matched come first,
 * and a long schedule shows what waits and the instalments around today, the rest on demand. Nothing shown changes a
 * figure: the totals of the schedule count every instalment, listed or not.
 */
class LoanLayoutTest extends LoanCase
{
    public function test_the_loans_with_instalments_to_match_come_first(): void
    {
        // Twelve monthly instalments from February: five are due on 15 June, none paid.
        $this->loan();

        // The calculation is an estimation: said before the fold, never in it.
        $this->page($this->alice)->assertSeeInOrder(['ce calcul est une', 'estimation', 'jamais l\'échéancier de votre banque', 'Ce qui n\'est pas calculé']);
        $this->page($this->alice)->assertSeeInOrder(['À rapprocher', '5 échéance(s) échue(s)', '« Prêt auto » (Courant Alice) : 5 échéance(s) échue(s) non rapprochée(s)', 'Voir l\'échéancier', 'Vos crédits', 'Prêt auto']);
    }

    public function test_a_long_schedule_shows_what_waits_and_the_instalments_around_today(): void
    {
        // Sixty instalments from January 2025, none paid: the eighteen due by 15 June 2026 wait for a payment.
        $loan = $this->loan(null, ['instalments' => 60, 'started_on' => '2024-12-05', 'first_due_on' => '2025-01-05']);

        $page = $this->page($this->alice, ['detail' => $loan->id])
            ->assertSee('25 échéance(s) sur 60 : celles qui attendent un paiement et les plus proches d\'aujourd\'hui.', false)
            ->assertSee('Afficher les 60 échéances');
        // Shown: the eighteen that wait — the oldest too —, then six after today's next one; not the later ones.
        $this->assertSame(25, substr_count($page->html(), 'wire:key="instalment-'));
        $html = $page->html();
        foreach (['05/01/2025', '05/06/2026', '05/07/2026', '05/01/2027'] as $day) {
            $this->assertStringContainsString('<td class="nowrap">'.$day.'</td>', $html);
        }
        foreach (['05/02/2027', '05/12/2029'] as $day) {
            $this->assertStringNotContainsString('<td class="nowrap">'.$day.'</td>', $html);
        }
        // The figures count the whole schedule: sixty instalments planned.
        $page->assertSeeInOrder(['Prévu sur tout l\'échéancier', '60 échéance(s) — estimation'], false);

        $page->set('wholeSchedule', true)->assertDontSee('Afficher les 60 échéances');
        $this->assertSame(60, substr_count($page->html(), 'wire:key="instalment-'));
    }

    public function test_the_head_of_the_page_names_no_loan_of_another_member_s_private_account(): void
    {
        $this->actingAs($this->bob);
        $this->loan($this->bobCourant, ['name' => 'Prêt de Bob']);

        $this->page($this->alice)->assertDontSee('À rapprocher')->assertDontSee('Prêt de Bob');
        $this->page($this->bob)->assertSee('« Prêt de Bob » (Courant Bob)');
    }
}
