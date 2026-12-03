<?php

namespace Tests\Unit\Wealth;

use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\LoanObservation;
use App\Wealth\NetWorth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

/**
 * The wealth of a day, worked out from one reading (REQ-21, AD-024; INV-13, INV-16): what is owned,
 * what is owed, the difference, what is missing, the history and the comparison of two days.
 *
 * No application runs here and no database is reachable: the reading is built by hand, so that a
 * wealth which needed to read anything again could not be worked out at all. It is read on 30 June
 * 2026, and every amount is plain arithmetic, in cents:
 *
 * - « Courant »: 1 000,00 known at the end of 2025; + 50,00 on 15 January (1 050,00), − 1 250,00 on
 *   10 March (− 200,00), + 1 400,00 on 2 May (1 200,00).
 * - « Livret », savings: 3 000,00 known on 1 February 2026, and nothing since.
 * - « Appartement », real estate, followed from 1 January 2026: 200 000,00 on 15 February,
 *   210 000,00 on 1 June.
 * - « Voiture », another asset, followed from 1 January 2026 and archived from 1 April: 8 000,00
 *   on 1 January.
 * - « Prêt »: 1 200,00 borrowed on 10 January 2026 without interest, six instalments of 200,00 due
 *   on the 10th from February to July; the first three are paid on their day, those of May and June
 *   have no payment.
 */
class NetWorthTest extends TestCase
{
    private function account(string $name, string $type, ?int $opening, ?string $on): Account
    {
        return (new Account)->setRawAttributes(['id' => $name, 'name' => $name, 'type' => $type, 'opening_balance_cents' => $opening, 'opening_balance_on' => $on]);
    }

    /**
     * @param  array<string, int>  $valuations  day => cents, oldest first
     */
    private function asset(string $name, string $type, string $from, ?string $endedOn, array $valuations): Asset
    {
        $asset = (new Asset)->setRawAttributes(['id' => $name, 'name' => $name, 'type' => $type, 'followed_from' => $from, 'ended_on' => $endedOn]);

        return $asset->setRelation('valuations', new Collection(array_map(
            fn (string $on, int $cents) => (new AssetValuation)->setRawAttributes(['valued_on' => $on, 'value_cents' => $cents]), array_keys($valuations), $valuations,
        )));
    }

    /**
     * A loan as App\Loans\Overview::read() gives it: 1 200,00 without interest in six instalments of 200,00.
     *
     * @param  list<?string>  $paidOn  the day the bank dated the payment of each instalment due, null without one
     * @param  list<array{string, int}>  $observations
     * @return array<string, mixed>
     */
    private function loan(string $name = 'Prêt', array $paidOn = ['2026-02-10', '2026-03-10', '2026-04-10', null, null], array $observations = [], ?string $endedOn = null): array
    {
        $rows = [];
        $before = 120000;
        foreach (['2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10'] as $at => $due) {
            $paid = $paidOn[$at] ?? null;
            $rows[] = [
                'instalment' => (new LoanInstalment)->setRawAttributes(['principal_cents' => 20000, 'balance_after_cents' => $before - 20000, 'source' => 'imported']),
                'due' => $due, 'before' => $before, 'total' => 20000, 'state' => $paid !== null ? 'paid' : ($due > '2026-06-30' ? 'planned' : 'unmatched'), 'line' => null,
                'paid' => $paid === null ? null : 20000, 'paid_on' => $paid, 'gap' => $paid === null ? null : 0, 'dormant' => false, 'proposal' => null,
            ];
            $before -= 20000;
        }

        return [
            'loan' => (new Loan)->setRawAttributes(['id' => $name, 'name' => $name, 'principal_cents' => 120000, 'started_on' => '2026-01-10', 'ended_on' => $endedOn]),
            'rows' => $rows,
            'observations' => new Collection(array_map(fn (array $observed) => (new LoanObservation)->setRawAttributes(['observed_on' => $observed[0], 'principal_cents' => $observed[1]]), $observations)),
        ];
    }

    /**
     * A reading as NetWorth::read() gives it, built by hand: the one of the class unless told otherwise.
     *
     * @param  list<Account>|null  $accounts
     * @param  array<string, list<array{string, int}>>|null  $movements  for each account, what moved since its opening balance, summed up day by day
     * @param  list<Asset>|null  $assets
     * @param  list<array<string, mixed>>|null  $loans
     * @return array<string, mixed>
     */
    private function reading(?array $accounts = null, ?array $movements = null, ?array $assets = null, ?array $loans = null): array
    {
        return [
            'scope' => 'accessible',
            'today' => CarbonImmutable::parse('2026-06-30'),
            'accounts' => new Collection($accounts ?? [$this->account('Courant', 'checking', 100000, '2025-12-31'), $this->account('Livret', 'savings', 300000, '2026-02-01')]),
            'movements' => $movements ?? ['Courant' => [['2026-01-15', 5000], ['2026-03-10', -120000], ['2026-05-02', 20000]], 'Livret' => []],
            'assets' => new Collection($assets ?? [
                $this->asset('Appartement', 'real_estate', '2026-01-01', null, ['2026-02-15' => 20000000, '2026-06-01' => 21000000]),
                $this->asset('Voiture', 'other', '2026-01-01', '2026-04-01', ['2026-01-01' => 800000]),
            ]),
            'loans' => $loans ?? [$this->loan()],
        ];
    }

    /**
     * A wealth in short: what is owned, what is owed, the difference, and the names of what is missing.
     *
     * @param  array<string, mixed>  $read
     * @return array{int, int, int, list<string>}
     */
    private function on(array $read, string $day): array
    {
        $state = NetWorth::on($read, CarbonImmutable::parse($day));
        $this->assertSame($state['missing'] === [], $state['complete']);
        $this->assertSame($state['gross'] - $state['debts'], $state['net']);

        return [$state['gross'], $state['debts'], $state['net'], array_column($state['missing'], 'name')];
    }

    public function test_the_wealth_of_each_day_is_what_is_owned_and_known_less_what_is_owed_and_known(): void
    {
        $read = $this->reading();
        $this->assertSame([
            // The savings are not known before 1 February; nothing else exists yet.
            '2025-12-31' => [100000, 0, 100000, ['Livret']],
            // The flat is followed but was never valued yet: missing, not zero. 1 050,00 + 8 000,00; the loan is taken.
            '2026-01-31' => [905000, 120000, 785000, ['Livret', 'Appartement']],
            // 1 050,00 + 3 000,00 + 200 000,00 + 8 000,00; 1 000,00 left of the loan.
            '2026-02-28' => [21205000, 100000, 21105000, []],
            // The current account is overdrawn by 200,00: owed, not taken off what is owned. 3 000,00 + 200 000,00 + 8 000,00; 200,00 + 800,00.
            '2026-03-31' => [21100000, 100000, 21000000, []],
            // The car is archived from 1 April: neither counted nor missing. 3 000,00 + 200 000,00; 200,00 + 600,00.
            '2026-04-30' => [20300000, 80000, 20220000, []],
            // 1 200,00 + 3 000,00 + 200 000,00 — the valuation of 1 June is not known yet; 600,00.
            '2026-05-31' => [20420000, 60000, 20360000, []],
            '2026-06-01' => [21420000, 60000, 21360000, []],
            '2026-06-30' => [21420000, 60000, 21360000, []],
        ], array_map(fn (string $day) => $this->on($read, $day), array_combine($days = ['2025-12-31', '2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-01', '2026-06-30'], $days)));
    }

    public function test_each_element_is_in_one_class_with_its_amount_its_origin_and_its_day(): void
    {
        $state = NetWorth::on($this->reading(), CarbonImmutable::parse('2026-03-31'));
        // Every class is there, in order, even when it holds nothing.
        $this->assertSame([array_keys(NetWorth::ASSETS), array_keys(NetWorth::DEBTS)], [array_keys($state['assets']), array_keys($state['liabilities'])]);
        $this->assertSame(['checking' => 0, 'savings' => 300000, 'investment' => 0, 'life_insurance' => 0, 'securities' => 0, 'real_estate' => 20000000, 'other' => 800000], array_map(fn (array $class) => $class['cents'], $state['assets']));
        $this->assertSame(['overdraft' => 20000, 'loan' => 80000], array_map(fn (array $class) => $class['cents'], $state['liabilities']));
        // The overdrawn account is on the side of the debts alone, for what is owed.
        $this->assertSame([[], [['kind' => 'account', 'id' => 'Courant', 'name' => 'Courant', 'cents' => 20000, 'origin' => 'balance', 'on' => null, 'estimated' => false, 'unpaid' => 0]]], [$state['assets']['checking']['items'], $state['liabilities']['overdraft']['items']]);

        $flat = $state['assets']['real_estate']['items'][0];
        $this->assertSame(['asset', 'Appartement', 20000000, 'valuation', '2026-02-15'], [$flat['kind'], $flat['name'], $flat['cents'], $flat['origin'], $flat['on']->toDateString()]);
        $loan = NetWorth::on($this->reading(), CarbonImmutable::parse('2026-06-30'))['liabilities']['loan']['items'][0];
        // By the payments, none of whose split was worked out here; the instalments of May and June have no payment.
        $this->assertSame(['loan', 'Prêt', 60000, 'payments', null, false, 2], [$loan['kind'], $loan['name'], $loan['cents'], $loan['origin'], $loan['on'], $loan['estimated'], $loan['unpaid']]);
        // Everything that is part of the perimeter on that day, known or not; the car is no part of it from April on.
        $this->assertSame(['account:Courant' => 'Courant', 'account:Livret' => 'Livret', 'asset:Appartement' => 'Appartement', 'asset:Voiture' => 'Voiture', 'loan:Prêt' => 'Prêt'], $state['elements']);
        $this->assertSame(['account:Courant', 'account:Livret', 'asset:Appartement', 'loan:Prêt'], array_keys(NetWorth::on($this->reading(), CarbonImmutable::parse('2026-04-01'))['elements']));
    }

    public function test_a_valuation_never_counts_before_its_day_and_an_asset_never_outside_the_days_it_is_followed(): void
    {
        $value = fn (Asset $asset, string $day): ?int => $asset->valuationOn($day)?->value_cents;
        $flat = $this->asset('Appartement', 'real_estate', '2026-01-01', null, ['2026-02-15' => 20000000, '2026-06-01' => 21000000]);
        $this->assertSame([null, 20000000, 20000000, 21000000, 21000000], [$value($flat, '2026-02-14'), $value($flat, '2026-02-15'), $value($flat, '2026-05-31'), $value($flat, '2026-06-01'), $value($flat, '2027-01-01')]);
        $car = $this->asset('Voiture', 'other', '2026-01-01', '2026-04-01', ['2026-01-01' => 800000]);
        $this->assertSame([false, true, true, false, false], [$car->isHeldOn('2025-12-31'), $car->isHeldOn('2026-01-01'), $car->isHeldOn('2026-03-31'), $car->isHeldOn('2026-04-01'), $car->isHeldOn('2026-06-30')]);

        // Worth nothing is a value — counted, for zero —; never valued is not known: missing.
        $read = $this->reading([], [], [
            $this->asset('Créance perdue', 'other', '2026-01-01', null, ['2026-03-01' => 0]),
            $this->asset('Jamais valorisé', 'investment', '2026-01-01', null, []),
            // Valued once, on a day after the one asked for: not known yet either.
            $this->asset('Valorisé plus tard', 'securities', '2026-01-01', null, ['2026-06-29' => 4200000]),
        ], []);
        $this->assertSame([0, 0, 0, ['Jamais valorisé', 'Valorisé plus tard']], $this->on($read, '2026-06-28'));
        $this->assertSame([4200000, 0, 4200000, ['Jamais valorisé']], $this->on($read, '2026-06-29'));
        $state = NetWorth::on($read, CarbonImmutable::parse('2026-06-28'));
        $this->assertSame([['Créance perdue' => 0], 'aucune valorisation au 28/06/2026 ni avant : sa valeur n’est pas connue'], [array_column($state['assets']['other']['items'], 'cents', 'name'), $state['missing'][0]['reason']]);
        // Before 1 March the first one is missing too; before it is followed, none of them is there at all.
        $this->assertSame([[0, 0, 0, ['Créance perdue', 'Jamais valorisé', 'Valorisé plus tard']], [0, 0, 0, []]], [$this->on($read, '2026-02-28'), $this->on($read, '2025-12-31')]);
    }

    public function test_a_balance_that_is_not_known_and_a_loan_that_does_not_hold_together_are_missing(): void
    {
        $read = $this->reading(
            [$this->account('Courant', 'checking', 100000, '2025-12-31'), $this->account('Sans solde', 'checking', null, null)],
            ['Courant' => []],
            [],
            // Its lender said 300,00 were left on 1 February, and three instalments of 200,00 were paid since: 300,00 − 600,00.
            [$this->loan('Prêt incohérent', observations: [['2026-02-01', 30000]]), $this->loan('Prêt sain')],
        );
        // Until 9 February nothing was paid since the observation: 300,00; the other loan: 1 200,00.
        $this->assertSame([100000, 150000, -50000, ['Sans solde']], $this->on($read, '2026-02-09'));
        // One payment: 100,00 left. Two: more repaid than observed — not known, never zero.
        $this->assertSame([100000, 110000, -10000, ['Sans solde']], $this->on($read, '2026-02-10'));
        $this->assertSame([100000, 80000, 20000, ['Sans solde', 'Prêt incohérent']], $this->on($read, '2026-03-10'));
        $state = NetWorth::on($read, CarbonImmutable::parse('2026-06-30'));
        $this->assertSame([
            ['kind' => 'account', 'id' => 'Sans solde', 'name' => 'Sans solde', 'class' => 'checking', 'reason' => 'aucun solde initial n’est renseigné : son solde n’est pas connu'],
            ['kind' => 'loan', 'id' => 'Prêt incohérent', 'name' => 'Prêt incohérent', 'class' => 'loan', 'reason' => 'son capital restant dû est incohérent : plus de capital remboursé que le montant dont le calcul part'],
        ], $state['missing']);
        // What is missing stays part of the perimeter, and the sums are those of what is known: 1 000,00 and 600,00.
        $this->assertSame([[100000, 60000, 40000, false], 4], [[$state['gross'], $state['debts'], $state['net'], $state['complete']], count($state['elements'])]);
        // Before its opening balance, an account is missing, and the reason says from when it is known.
        $before = NetWorth::on($read, CarbonImmutable::parse('2025-12-30'));
        $this->assertSame([[0, 0, 0, false], 'son solde n’est pas connu avant son solde initial du 31/12/2025'], [[$before['gross'], $before['debts'], $before['net'], $before['complete']], $before['missing'][0]['reason']]);
    }

    public function test_how_much_is_known_of_each_sum_is_told_apart_and_a_sum_nothing_is_known_of_has_no_figure(): void
    {
        // Each sum a wealth is read by, on 30 June 2026 unless told otherwise: how much is known of it, then its
        // figure — none when it is not one.
        $told = function (array $read, string $day = '2026-06-30'): array {
            $state = NetWorth::on($read, CarbonImmutable::parse($day));
            $told = [];
            foreach (NetWorth::SUMS as $what => [$side, $classes]) {
                $told[$what] = [NetWorth::known($state, $side, $classes), NetWorth::figure($state, $what)];
            }

            return $told;
        };
        $current = $this->account('Courant', 'checking', 100000, '2025-12-31');
        $blind = $this->account('Sans solde', 'checking', null, null);
        $unvalued = $this->asset('Jamais valorisé', 'investment', '2026-01-01', null, []);
        // Its lender said 300,00 were left on 1 February, and 600,00 were repaid since: no value. The other: 600,00 left.
        [$wrong, $sound] = [$this->loan('Prêt incohérent', observations: [['2026-02-01', 30000]]), $this->loan('Prêt sain')];

        // Nothing is followed: nothing is part of any sum, and none is a figure — not even zero.
        $this->assertSame(array_fill_keys(array_keys(NetWorth::SUMS), ['none', null]), $told($this->reading([], [], [], [])));

        // Everything is known, at the end of February: each sum is exact; no account is overdrawn — zero, exactly.
        $this->assertSame([
            'bank' => ['whole', 405000], 'other' => ['whole', 20800000], 'gross' => ['whole', 21205000],
            'overdraft' => ['none', 0], 'loan' => ['whole', 100000], 'debts' => ['whole', 100000], 'net' => ['whole', 21105000],
        ], $told($this->reading(), '2026-02-28'));

        // At the end of January the savings and the flat are not known: 1 050,00 of balances and the 8 000,00 of the
        // car are sums of what is known. The savings may be overdrawn: no overdraft is known, none is said to be nil,
        // and the debts — the 1 200,00 of the loan — are not said whole.
        $this->assertSame([
            'bank' => ['partial', 105000], 'other' => ['partial', 800000], 'gross' => ['partial', 905000],
            'overdraft' => ['open', null], 'loan' => ['whole', 120000], 'debts' => ['partial', 120000], 'net' => ['partial', 785000],
        ], $told($this->reading(), '2026-01-31'));
        // Class by class: nothing known of the savings nor of real estate, all of the rest, and no placement at all.
        $january = NetWorth::on($this->reading(), CarbonImmutable::parse('2026-01-31'));
        $this->assertSame(['whole', 'unknown', 'none', 'none', 'none', 'unknown', 'whole'], array_map(fn (string $class) => NetWorth::known($january, 'assets', [$class]), array_keys(NetWorth::ASSETS)));

        // The only debt is not known: what is owed has no figure — never zero —, and neither has the net wealth,
        // though everything owned is known. The sums of the state itself are what they were: those of what is known.
        $owed = $this->reading([$current], ['Courant' => []], [], [$wrong]);
        $this->assertSame([
            'bank' => ['whole', 100000], 'other' => ['none', 0], 'gross' => ['whole', 100000],
            'overdraft' => ['none', 0], 'loan' => ['unknown', null], 'debts' => ['unknown', null], 'net' => ['unknown', null],
        ], $told($owed));
        $this->assertSame([100000, 0, 100000, ['Prêt incohérent']], $this->on($owed, '2026-06-30'));
        // One debt of two is not known: 600,00 known, said in part — and 1 000,00 − 600,00 of net wealth, in part too.
        $this->assertSame([
            'bank' => ['whole', 100000], 'other' => ['none', 0], 'gross' => ['whole', 100000],
            'overdraft' => ['none', 0], 'loan' => ['partial', 60000], 'debts' => ['partial', 60000], 'net' => ['partial', 40000],
        ], $told($this->reading([$current], ['Courant' => []], [], [$wrong, $sound])));

        // Nothing owned is known — an asset never valued —, and the debt is, wholly: no net wealth is worked out.
        $this->assertSame([
            'bank' => ['none', 0], 'other' => ['unknown', null], 'gross' => ['unknown', null],
            'overdraft' => ['none', 0], 'loan' => ['whole', 60000], 'debts' => ['whole', 60000], 'net' => ['unknown', null],
        ], $told($this->reading([], [], [$unvalued], [$sound])));

        // An account whose balance is not known, alone: nothing owned is known, and no debt is — which is not no debt.
        $this->assertSame([
            'bank' => ['unknown', null], 'other' => ['none', 0], 'gross' => ['unknown', null],
            'overdraft' => ['open', null], 'loan' => ['none', 0], 'debts' => ['open', null], 'net' => ['unknown', null],
        ], $told($this->reading([$blind], [], [], [])));
        // With a loan that is known: the debts keep its 600,00, in part, and the net wealth still has no figure.
        $this->assertSame([
            'bank' => ['unknown', null], 'other' => ['none', 0], 'gross' => ['unknown', null],
            'overdraft' => ['open', null], 'loan' => ['whole', 60000], 'debts' => ['partial', 60000], 'net' => ['unknown', null],
        ], $told($this->reading([$blind], [], [], [$sound])));

        // An account overdrawn by 500,00 and a loan that is not known: nothing is owned at all — zero, exactly —, and
        // what is owed is known in part: − 500,00 of net wealth, in part.
        $this->assertSame([
            'bank' => ['none', 0], 'other' => ['none', 0], 'gross' => ['none', 0],
            'overdraft' => ['whole', 50000], 'loan' => ['unknown', null], 'debts' => ['partial', 50000], 'net' => ['partial', -50000],
        ], $told($this->reading([$this->account('Courant', 'checking', -50000, '2025-12-31')], ['Courant' => []], [], [$wrong])));
    }

    public function test_a_loan_is_a_debt_from_the_day_it_is_taken_until_it_is_over_with_where_its_value_comes_from(): void
    {
        $debts = function (array $loan, string $day): array {
            $state = NetWorth::on($this->reading([], [], [], [$loan]), CarbonImmutable::parse($day));

            return array_map(fn (array $item) => [$item['cents'], $item['origin'], $item['on']?->toDateString()], $state['liabilities']['loan']['items']) + ['elements' => count($state['elements']), 'net' => $state['net']];
        };
        // Not taken yet: no debt, and nothing missing. Then by the payments.
        $this->assertSame(['elements' => 0, 'net' => 0], $debts($this->loan(), '2026-01-09'));
        $this->assertSame([[120000, 'payments', null], 'elements' => 1, 'net' => -120000], $debts($this->loan(), '2026-01-10'));
        // Said to be over on 1 June: a debt until 31 May, none from then on.
        $ended = $this->loan(endedOn: '2026-06-01');
        $this->assertSame([[[60000, 'payments', null], 'elements' => 1, 'net' => -60000], ['elements' => 0, 'net' => 0]], [$debts($ended, '2026-05-31'), $debts($ended, '2026-06-01')]);
        // Observed at 750,00 on 20 March: that amount from that day, then less the payment the bank dated after it.
        $observed = $this->loan(observations: [['2026-03-20', 75000]]);
        $this->assertSame([[[80000, 'payments', null], 'elements' => 1, 'net' => -80000], [[75000, 'observed', '2026-03-20'], 'elements' => 1, 'net' => -75000], [[55000, 'updated', '2026-03-20'], 'elements' => 1, 'net' => -55000]],
            [$debts($observed, '2026-03-19'), $debts($observed, '2026-03-20'), $debts($observed, '2026-04-10')]);
    }

    public function test_a_negative_net_wealth_is_a_wealth_and_a_day_to_come_reads_as_today(): void
    {
        $read = $this->reading([$this->account('Courant', 'checking', -50000, '2025-12-31')], ['Courant' => [['2026-07-15', 999900]]], [], [$this->loan()]);
        // 500,00 of overdraft and 600,00 of loan, and nothing owned: complete all the same.
        $state = NetWorth::on($read, CarbonImmutable::parse('2026-06-30'));
        $this->assertSame([0, 110000, -110000, true, []], [$state['gross'], $state['debts'], $state['net'], $state['complete'], $state['missing']]);
        // Asked for a day after the one of the reading, the wealth is the one of that day: nothing of the future is counted.
        $later = NetWorth::on($read, CarbonImmutable::parse('2026-12-31'));
        $this->assertSame(['2026-06-30', -110000], [$later['day']->toDateString(), $later['net']]);
        $this->assertSame('2026-06-30', NetWorth::history($read, CarbonImmutable::parse('2027-03-15'))['months'][12]['day']->toDateString());
        // Nothing followed at all: nothing owned, nothing owed, nothing missing — and nothing that is part of it.
        $empty = NetWorth::on($this->reading([], [], [], []), CarbonImmutable::parse('2026-06-30'));
        $this->assertSame([0, 0, 0, true, []], [$empty['gross'], $empty['debts'], $empty['net'], $empty['complete'], $empty['elements']]);
    }

    public function test_the_balance_of_an_account_is_its_opening_balance_and_what_moved_since(): void
    {
        $read = $this->reading();
        [$current, $savings] = $read['accounts']->all();
        $this->assertSame([null, 100000, 100000, 105000, 105000, -20000, -20000, 120000, 120000], array_map(
            fn (string $day) => NetWorth::balance($read, $current, $day),
            ['2025-12-30', '2025-12-31', '2026-01-14', '2026-01-15', '2026-03-09', '2026-03-10', '2026-05-01', '2026-05-02', '2026-06-30'],
        ));
        $this->assertSame([null, 300000, 300000], [NetWorth::balance($read, $savings, '2026-01-31'), NetWorth::balance($read, $savings, '2026-02-01'), NetWorth::balance($read, $savings, '2026-06-30')]);
        $this->assertNull(NetWorth::balance($read, $this->account('Sans solde', 'checking', null, null), '2026-06-30'));
    }

    public function test_the_history_is_the_end_of_each_of_twelve_months_then_the_day_and_the_end_of_each_year_known(): void
    {
        $days = fn (array $ends): array => array_map(fn (CarbonImmutable $end) => $end->toDateString(), $ends);
        $this->assertSame(
            ['2025-06-30', '2025-07-31', '2025-08-31', '2025-09-30', '2025-10-31', '2025-11-30', '2025-12-31', '2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-15'],
            $days(NetWorth::monthEnds(CarbonImmutable::parse('2026-06-15'))),
        );
        // The day studied is itself the end of a month, in a leap year: its month is given once, by that day.
        $leap = $days(NetWorth::monthEnds(CarbonImmutable::parse('2024-03-31')));
        $this->assertSame([13, '2023-03-31', '2023-04-30', '2024-01-31', '2024-02-29', '2024-03-31'], [count($leap), $leap[0], $leap[1], $leap[10], $leap[11], $leap[12]]);
        $this->assertSame(['2025-12-31', '2026-01-01'], array_slice($days(NetWorth::monthEnds(CarbonImmutable::parse('2026-01-01'))), -2));

        $read = $this->reading();
        $history = NetWorth::history($read, CarbonImmutable::parse('2026-06-30'));
        $points = fn (array $states): array => array_map(fn (array $state) => [$state['day']->toDateString(), $state['gross'], $state['debts'], $state['net'], $state['complete']], $states);
        $this->assertSame([
            // Before the end of 2025 neither balance is known.
            ['2025-06-30', 0, 0, 0, false], ['2025-07-31', 0, 0, 0, false], ['2025-08-31', 0, 0, 0, false], ['2025-09-30', 0, 0, 0, false], ['2025-10-31', 0, 0, 0, false], ['2025-11-30', 0, 0, 0, false],
            ['2025-12-31', 100000, 0, 100000, false], ['2026-01-31', 905000, 120000, 785000, false],
            ['2026-02-28', 21205000, 100000, 21105000, true], ['2026-03-31', 21100000, 100000, 21000000, true], ['2026-04-30', 20300000, 80000, 20220000, true],
            ['2026-05-31', 20420000, 60000, 20360000, true], ['2026-06-30', 21420000, 60000, 21360000, true],
        ], $points($history['months']));
        // The first year something owned is known for is 2025 — a balance —, then the day studied.
        $this->assertSame([['2025-12-31', 100000, 0, 100000, false], ['2026-06-30', 21420000, 60000, 21360000, true]], $points($history['years']));

        // A balance known since 2023: each year since, then the day; with nothing known at all, the day alone.
        $old = $this->reading([$this->account('Ancien', 'savings', 70000, '2023-05-01')], ['Ancien' => [['2024-06-01', 1000], ['2025-06-01', 3000]]], [], []);
        $this->assertSame([['2023-12-31', 70000, 0, 70000, true], ['2024-12-31', 71000, 0, 71000, true], ['2025-12-31', 73000, 0, 73000, true], ['2026-03-15', 73000, 0, 73000, true]], $points(NetWorth::history($old, CarbonImmutable::parse('2026-03-15'))['years']));
        $this->assertSame([['2026-06-30', 0, 0, 0, true]], $points(NetWorth::history($this->reading([], [], [], []), CarbonImmutable::parse('2026-06-30'))['years']));
        // A valuation alone dates the first year too.
        $valued = $this->reading([], [], [$this->asset('Terrain', 'real_estate', '2024-11-01', null, ['2024-11-01' => 5000000])], []);
        $this->assertSame([['2024-12-31', 5000000, 0, 5000000, true], ['2025-12-31', 5000000, 0, 5000000, true], ['2026-06-30', 5000000, 0, 5000000, true]], $points(NetWorth::history($valued, CarbonImmutable::parse('2026-06-30'))['years']));
    }

    public function test_the_change_between_two_days_is_told_in_parts_that_add_up(): void
    {
        $read = $this->reading();
        $between = fn (string $first, string $second): array => NetWorth::evolution(NetWorth::on($read, CarbonImmutable::parse($first)), NetWorth::on($read, CarbonImmutable::parse($second)));

        // From the end of February to the end of March: the current account went from 1 050,00 to an overdraft of
        // 200,00, and an instalment was paid.
        $march = $between('2026-02-28', '2026-03-31');
        $this->assertSame([
            'bank' => ['first' => 405000, 'second' => 300000, 'change' => -105000],
            'other' => ['first' => 20800000, 'second' => 20800000, 'change' => 0],
            'gross' => ['first' => 21205000, 'second' => 21100000, 'change' => -105000],
            'overdraft' => ['first' => 0, 'second' => 20000, 'change' => 20000],
            'loan' => ['first' => 100000, 'second' => 80000, 'change' => -20000],
            'debts' => ['first' => 100000, 'second' => 100000, 'change' => 0],
            'net' => ['first' => 21105000, 'second' => 21000000, 'change' => -105000],
        ], $march['rows']);
        $this->assertSame([true, [], '2026-02-28', '2026-03-31'], [$march['comparable'], $march['reasons'], $march['first']['day']->toDateString(), $march['second']['day']->toDateString()]);

        // Between two days everything is known of, the parts add up.
        foreach ([['2026-02-28', '2026-06-30'], ['2026-02-28', '2026-04-30'], ['2026-03-31', '2026-05-31'], ['2026-05-31', '2026-06-30']] as [$first, $second]) {
            $rows = $between($first, $second)['rows'];
            $this->assertSame($rows['net']['change'], $rows['bank']['change'] + $rows['other']['change'] - $rows['debts']['change'], "{$first} → {$second}");
            $this->assertSame([$rows['gross']['change'], $rows['debts']['change']], [$rows['bank']['change'] + $rows['other']['change'], $rows['overdraft']['change'] + $rows['loan']['change']]);
            foreach ($rows as $row) {
                $this->assertSame($row['change'], $row['second'] - $row['first']);
            }
        }
        // At the end of 2025 the savings are not known: 1 000,00 of balances, known in part; no debt is known, and
        // none is said to be zero — the savings may be overdrawn —, so the debts have neither a figure nor a change.
        // On 30 June: 1 200,00 + 3 000,00; 210 000,00; 600,00 of loan.
        $this->assertSame([
            'bank' => ['first' => 100000, 'second' => 420000, 'change' => 320000],
            'other' => ['first' => 0, 'second' => 21000000, 'change' => 21000000],
            'gross' => ['first' => 100000, 'second' => 21420000, 'change' => 21320000],
            'overdraft' => ['first' => null, 'second' => 0, 'change' => null],
            'loan' => ['first' => 0, 'second' => 60000, 'change' => 60000],
            'debts' => ['first' => null, 'second' => 60000, 'change' => null],
            'net' => ['first' => 100000, 'second' => 21360000, 'change' => 21260000],
        ], $between('2025-12-31', '2026-06-30')['rows']);
        // At the end of January the savings and the flat are not known: 1 050,00; the car, 8 000,00; the loan,
        // 1 200,00, the only debt that is known. At the end of April: 3 000,00; 200 000,00; 200,00 + 600,00.
        $this->assertSame([
            'bank' => ['first' => 105000, 'second' => 300000, 'change' => 195000],
            'other' => ['first' => 800000, 'second' => 20000000, 'change' => 19200000],
            'gross' => ['first' => 905000, 'second' => 20300000, 'change' => 19395000],
            'overdraft' => ['first' => null, 'second' => 20000, 'change' => null],
            'loan' => ['first' => 120000, 'second' => 60000, 'change' => -60000],
            'debts' => ['first' => 120000, 'second' => 80000, 'change' => -40000],
            'net' => ['first' => 785000, 'second' => 20220000, 'change' => 19435000],
        ], $between('2026-01-31', '2026-04-30')['rows']);

        // The car left the perimeter on 1 April: the figures are given, and so is the reason not to read them as a loss.
        $april = $between('2026-03-31', '2026-04-30');
        $this->assertSame([false, ['présent(s) au 31/03/2026 et plus au 30/04/2026 : Voiture'], -800000], [$april['comparable'], $april['reasons'], $april['rows']['other']['change']]);
        // A day that is incomplete, and things that were not there yet: each reason is given.
        $start = $between('2025-12-31', '2026-01-31');
        $this->assertSame([false, [
            'le patrimoine au 31/12/2025 est incomplet : 1 élément(s) manquant(s)',
            'le patrimoine au 31/01/2026 est incomplet : 2 élément(s) manquant(s)',
            'présent(s) au 31/01/2026 et pas au 31/12/2025 : Appartement, Voiture, Prêt',
        ]], [$start['comparable'], $start['reasons']]);
        // The valuation of 1 June is a change of value between two comparable days: + 10 000,00, and nothing else moved.
        $june = $between('2026-05-31', '2026-06-30');
        $this->assertSame([true, 0, 1000000, 0, 1000000], [$june['comparable'], $june['rows']['bank']['change'], $june['rows']['other']['change'], $june['rows']['debts']['change'], $june['rows']['net']['change']]);
    }

    public function test_a_day_nothing_is_known_of_has_no_sum_and_no_change_is_worked_out_from_it(): void
    {
        $between = fn (array $read, string $first, string $second): array => NetWorth::evolution(NetWorth::on($read, CarbonImmutable::parse($first)), NetWorth::on($read, CarbonImmutable::parse($second)));
        $whats = ['bank', 'other', 'gross', 'overdraft', 'loan', 'debts', 'net'];

        // One savings account, 700,00 since 1 May 2023: the day before, nothing is known of it — neither a zero, nor a
        // gain of 700,00 —, whichever of the two days it is.
        $read = $this->reading([$this->account('Ancien', 'savings', 70000, '2023-05-01')], [], [], []);
        // What nothing is part of — no other asset, no loan — is zero, exactly; what the account is part of has no
        // figure: its balances, what is owned, what is owed — it may be overdrawn —, and the net wealth.
        $since = $between($read, '2023-04-30', '2023-12-31');
        $this->assertSame($whats, array_keys($since['rows']));
        $this->assertSame([null, 0, null, null, 0, null, null], array_column($since['rows'], 'first'));
        $this->assertSame([70000, 0, 70000, 0, 0, 0, 70000], array_column($since['rows'], 'second'));
        $this->assertSame([null, 0, null, null, 0, null, null], array_column($since['rows'], 'change'));
        $this->assertSame([false, ['le patrimoine au 30/04/2023 est inconnu : aucun des 1 élément(s) n’a de valeur connue']], [$since['comparable'], $since['reasons']]);
        $both = $between($read, '2023-03-31', '2023-04-30');
        $nil = ['first' => null, 'second' => null, 'change' => null];
        $zero = ['first' => 0, 'second' => 0, 'change' => 0];
        $this->assertSame(['bank' => $nil, 'other' => $zero, 'gross' => $nil, 'overdraft' => $nil, 'loan' => $zero, 'debts' => $nil, 'net' => $nil], $both['rows']);
        $this->assertSame([
            'le patrimoine au 31/03/2023 est inconnu : aucun des 1 élément(s) n’a de valeur connue',
            'le patrimoine au 30/04/2023 est inconnu : aucun des 1 élément(s) n’a de valeur connue',
        ], $both['reasons']);

        // Nothing followed at all: no sum either, and nothing to say of two days that hold the same nothing.
        $nothing = $between($this->reading([], [], [], []), '2026-05-31', '2026-06-30');
        $this->assertSame(array_fill_keys($whats, ['first' => null, 'second' => null, 'change' => null]), $nothing['rows']);
        $this->assertSame([true, []], [$nothing['comparable'], $nothing['reasons']]);

        // An asset followed and valued from 1 June, and nothing before: the day before has nothing to compare with.
        $valued = $this->reading([], [], [$this->asset('Terrain', 'real_estate', '2026-06-01', null, ['2026-06-01' => 5000000])], []);
        $arrived = $between($valued, '2026-05-31', '2026-06-30');
        $this->assertSame(['first' => null, 'second' => 5000000, 'change' => null], $arrived['rows']['net']);
        $this->assertSame([false, ['présent(s) au 30/06/2026 et pas au 31/05/2026 : Terrain']], [$arrived['comparable'], $arrived['reasons']]);

        // Known in part, a day keeps the sums of what is known of it, and its changes: 700,00 on both days beside an
        // account without opening balance.
        $partial = $between($this->reading([$this->account('Ancien', 'savings', 70000, '2023-05-01'), $this->account('Sans solde', 'checking', null, null)], [], [], []), '2023-05-31', '2023-12-31');
        $kept = ['first' => 70000, 'second' => 70000, 'change' => 0];
        $this->assertSame(['bank' => $kept, 'other' => $zero, 'gross' => $kept, 'overdraft' => $nil, 'loan' => $zero, 'debts' => $nil, 'net' => $kept], $partial['rows']);
        $this->assertSame([
            'le patrimoine au 31/05/2023 est incomplet : 1 élément(s) manquant(s)',
            'le patrimoine au 31/12/2023 est incomplet : 1 élément(s) manquant(s)',
        ], $partial['reasons']);
    }
}
