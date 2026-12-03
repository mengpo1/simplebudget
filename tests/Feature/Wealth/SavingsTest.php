<?php

namespace Tests\Feature\Wealth;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Wealth\NetWorth;
use App\Wealth\Savings;
use Carbon\CarbonImmutable;

/**
 * What the savings accounts of a perimeter tell (REQ-21, AD-024): their balances, their sum month
 * after month, and what moved on them over a year — deposits, withdrawals, interest really
 * received, adjustments —, which adds up to the change of their balance. Every expected figure is
 * worked out by hand from the table of WealthCase and from the lines each test adds.
 */
class SavingsTest extends WealthCase
{
    /**
     * @return array<string, mixed>
     */
    private function savings(User $reader, string $scope = 'accessible', ?string $on = null): array
    {
        $this->actingAs($reader);

        return Savings::of(NetWorth::read($scope, CarbonImmutable::today()), $on === null ? CarbonImmutable::today() : CarbonImmutable::parse($on));
    }

    /**
     * What moved over each of the two years told, by account then in all: [first day, last day, name => parts].
     *
     * @param  array<string, mixed>  $savings
     * @return list<array{string, string, array<string, array<string, ?int>>}>
     */
    private function moved(array $savings): array
    {
        return array_map(fn (array $year) => [
            $year['from']->toDateString(), $year['to']->toDateString(),
            array_column(array_map(fn (array $row) => ['name' => $row['account']->name, 'moved' => $row['moved']], $year['rows']), 'moved', 'name') + ['Total' => $year['total']],
        ], $savings['years']);
    }

    /** A second savings account of Alice, known at the end of 2024: 1 000,00. */
    private function second(): Account
    {
        return Account::factory()->ownedBy($this->alice)->opening(100000, '2024-12-31')->create(['name' => 'Livret B', 'type' => AccountType::Savings]);
    }

    private function adjustment(Account $account, string $on, int $cents): Transaction
    {
        $line = new Transaction(['amount_cents' => $cents, 'booked_on' => $on, 'label' => 'Ajustement de test']);
        $line->account_id = $account->id;
        $line->kind = TransactionKind::Adjustment;
        $line->save();

        return $line;
    }

    public function test_the_savings_of_a_perimeter_are_its_savings_accounts_with_their_balances_month_after_month(): void
    {
        $savings = $this->savings($this->alice);
        $this->assertSame([['Livret Alice', 517500]], array_map(fn (array $entry) => [$entry['account']->name, $entry['balance']], $savings['accounts']));
        $this->assertSame([517500, 0], [$savings['total'], $savings['unknown']]);
        // The same accounts and the same amount as the class « Épargne » of the wealth: nothing is added to it here.
        $this->assertSame($this->wealth($this->alice)['assets']['savings']['cents'], $savings['total']);
        $this->assertSame([
            // Not known before the end of 2025: never zero, one balance is unknown.
            ['2025-06-30', 0, 1], ['2025-07-31', 0, 1], ['2025-08-31', 0, 1], ['2025-09-30', 0, 1], ['2025-10-31', 0, 1], ['2025-11-30', 0, 1],
            // 5 000,00; + 75,00 of interest; + 300,00 received in March; − 200,00 withdrawn in May.
            ['2025-12-31', 500000, 0], ['2026-01-31', 507500, 0], ['2026-02-28', 507500, 0], ['2026-03-31', 537500, 0], ['2026-04-30', 537500, 0], ['2026-05-31', 517500, 0], ['2026-06-15', 517500, 0],
        ], array_map(fn (array $point) => [$point['day']->toDateString(), $point['total'], $point['unknown']], $savings['months']));

        // Her private perimeter holds it; the common one, Bob and Carol have no savings account at all.
        $this->assertSame(517500, $this->savings($this->alice, 'private')['total']);
        foreach ([$this->savings($this->alice, 'common'), $this->savings($this->bob), $this->savings($this->carol), $this->savings($this->admin)] as $none) {
            $this->assertSame([[], 0, 0], [$none['accounts'], $none['total'], $none['unknown']]);
            $this->assertSame([[], []], [$none['years'][0]['rows'], $none['years'][1]['rows']]);
        }

        // On a day of the past: the balance of that day, and the twelve months before its month.
        $march = $this->savings($this->alice, 'accessible', '2026-03-01');
        $this->assertSame([507500, '2025-03-31', '2026-02-28', '2026-03-01'], [$march['total'], $march['months'][0]['day']->toDateString(), $march['months'][11]['day']->toDateString(), $march['months'][12]['day']->toDateString()]);
        // An account without opening balance is unknown, and the total says it is partial: never zero for it.
        Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Livret sans solde', 'type' => AccountType::Savings]);
        $partial = $this->savings($this->alice);
        $this->assertSame([[['Livret Alice', 517500], ['Livret sans solde', null]], 517500, 1], [array_map(fn (array $entry) => [$entry['account']->name, $entry['balance']], $partial['accounts']), $partial['total'], $partial['unknown']]);
    }

    public function test_deposits_withdrawals_interest_and_adjustments_add_up_to_the_change_of_the_balance(): void
    {
        // As WealthCase leaves it, from 1 January to 15 June 2026: 300,00 received by transfer, 200,00 withdrawn, 75,00 of interest.
        $this->assertSame([
            ['2026-01-01', '2026-06-15', [
                'Livret Alice' => ['deposits' => 30000, 'withdrawals' => -20000, 'interest' => 7500, 'adjustments' => 0, 'change' => 17500],
                'Total' => ['deposits' => 30000, 'withdrawals' => -20000, 'interest' => 7500, 'adjustments' => 0, 'change' => 17500],
            ]],
            // In 2025 nothing moved that is known, and the balance at the end of 2024 is not: the change is not known — not zero.
            ['2025-01-01', '2025-12-31', [
                'Livret Alice' => ['deposits' => 0, 'withdrawals' => 0, 'interest' => 0, 'adjustments' => 0, 'change' => null],
                'Total' => ['deposits' => 0, 'withdrawals' => 0, 'interest' => 0, 'adjustments' => 0, 'change' => null],
            ]],
        ], $this->moved($this->savings($this->alice)));

        // A second savings account, known since the end of 2024, and more lines of every kind.
        $second = $this->second();
        $interest = $this->common('assets.interest');
        // Each line has a label of its own: a category chosen for one is followed by no other.
        $this->line($second, '2025-03-01', 5000, 'Oph');                                 // a deposit of 2025
        $this->line($second, '2025-12-31', 900, 'Opi')->categorise($interest);           // interest of 2025, on its last day
        Transfer::between($this->livret, $second, 10000, CarbonImmutable::parse('2026-02-01'), 'Opg');   // from one savings account to the other
        $this->line($second, '2026-01-10', -100, 'Opj')->categorise($interest);          // interest taken back by the bank
        $this->line($this->livret, '2026-04-20', 4000, 'Opk')->categorise($this->common('work.salary'));   // income that is no interest: a deposit
        $this->adjustment($this->livret, '2026-04-15', 1234);
        $this->line($this->livret, '2026-05-02', 77700, 'Opl')->delete();                // removed: counts for nothing
        $this->travelTo('2026-07-02 12:00');
        $this->line($this->livret, '2026-07-01', 66600, 'Opm');                          // dated after today once the clock is back
        $this->travelTo('2026-06-15 12:00');
        $this->assertSame([1, 1], [Transaction::query()->futureDated()->count(), Transaction::onlyTrashed()->count()]);

        $savings = $this->savings($this->alice);
        $this->assertSame([
            ['2026-01-01', '2026-06-15', [
                // 300,00 received + 40,00 of other income; 200,00 withdrawn + 100,00 moved to the other account; 75,00; 12,34.
                'Livret Alice' => ['deposits' => 34000, 'withdrawals' => -30000, 'interest' => 7500, 'adjustments' => 1234, 'change' => 12734],
                // 100,00 received from the first; 1,00 of interest taken back.
                'Livret B' => ['deposits' => 10000, 'withdrawals' => 0, 'interest' => -100, 'adjustments' => 0, 'change' => 9900],
                'Total' => ['deposits' => 44000, 'withdrawals' => -30000, 'interest' => 7400, 'adjustments' => 1234, 'change' => 22634],
            ]],
            ['2025-01-01', '2025-12-31', [
                'Livret Alice' => ['deposits' => 0, 'withdrawals' => 0, 'interest' => 0, 'adjustments' => 0, 'change' => null],
                // 50,00 paid in and 9,00 of interest: 1 000,00 at the end of 2024, 1 059,00 at the end of 2025.
                'Livret B' => ['deposits' => 5000, 'withdrawals' => 0, 'interest' => 900, 'adjustments' => 0, 'change' => 5900],
                // The change of the whole is not known while the change of one account is not.
                'Total' => ['deposits' => 5000, 'withdrawals' => 0, 'interest' => 900, 'adjustments' => 0, 'change' => null],
            ]],
        ], $this->moved($savings));
        // 5 000,00 + 127,34 and 1 059,00 + 99,00.
        $this->assertSame([[['Livret Alice', 512734], ['Livret B', 115800]], 628534], [array_map(fn (array $entry) => [$entry['account']->name, $entry['balance']], $savings['accounts']), $savings['total']]);

        // The identity, wherever both balances are known: the four parts are the change of the balance, to the cent.
        foreach ([$savings, $this->savings($this->alice, 'accessible', '2026-03-31'), $this->savings($this->alice, 'private', '2026-01-09'), $this->savings($this->alice, 'accessible', '2027-01-01')] as $told) {
            foreach ($told['years'] as $year) {
                foreach ([...$year['rows'], ['account' => null, 'moved' => $year['total']]] as $row) {
                    if ($row['moved']['change'] !== null) {
                        $this->assertSame($row['moved']['change'], $row['moved']['deposits'] + $row['moved']['withdrawals'] + $row['moved']['interest'] + $row['moved']['adjustments']);
                    }
                }
            }
        }
        // Studied on 31 March: what moved until that day alone — 300,00 received, 100,00 moved out, 75,00 of interest.
        $this->assertSame(
            ['Livret Alice' => ['deposits' => 30000, 'withdrawals' => -10000, 'interest' => 7500, 'adjustments' => 0, 'change' => 27500], 'Livret B' => ['deposits' => 10000, 'withdrawals' => 0, 'interest' => -100, 'adjustments' => 0, 'change' => 9900]],
            array_slice($this->moved($this->savings($this->alice, 'accessible', '2026-03-31'))[0][2], 0, 2),
        );
    }

    public function test_money_moved_to_savings_stays_a_transfer_and_interest_is_what_the_reader_sees_classified_as_such(): void
    {
        // A joint savings account, with interest classified in the common category by Alice.
        $shared = Account::factory()->ownedBy($this->alice)->joint()->opening(100000, '2025-12-31')->create(['name' => 'Compte épargne commun', 'type' => AccountType::Savings]);
        $this->line($shared, '2026-02-01', 2000, 'Opn')->categorise($this->common('assets.interest'));
        $period = Period::year(2026);
        $totals = Analysis::totals($period, null);
        Transfer::between($this->joint, $shared, 15000, CarbonImmutable::parse('2026-04-10'), 'Opg');
        // Neither income nor expense: no total of the analyses moves.
        $this->assertSame($totals, Analysis::totals($period, null));

        // The common perimeter is the same for both members: 1 000,00 + 20,00 + 150,00.
        $expected = ['Compte épargne commun' => ['deposits' => 15000, 'withdrawals' => 0, 'interest' => 2000, 'adjustments' => 0, 'change' => 17000]];
        foreach ([$this->alice, $this->bob] as $member) {
            $common = $this->savings($member, 'common');
            $this->assertSame([117000, $expected + ['Total' => $expected['Compte épargne commun']]], [$common['total'], $this->moved($common)[0][2]]);
        }
        // Bob sees the joint savings and nothing of Alice's own; Carol sees neither.
        $this->assertSame([['Compte épargne commun'], 117000], [array_map(fn (array $entry) => $entry['account']->name, $this->savings($this->bob)['accounts']), $this->savings($this->bob)['total']]);
        $this->assertSame([['Compte épargne commun', 'Livret Alice'], 634500], [array_map(fn (array $entry) => $entry['account']->name, $this->savings($this->alice)['accounts']), $this->savings($this->alice)['total']]);
        $this->assertSame([], $this->savings($this->carol)['accounts']);
    }
}
