<?php

namespace Tests\Feature\Wealth;

use App\Enums\AccountType;
use App\Enums\AssetType;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Loans\Overview;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Wealth\NetWorth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The wealth of a perimeter on a day (REQ-21, AD-024; INV-13, INV-16): what is owned, what is owed
 * and the difference, read from the register, the valuations and the loans of the household of
 * WealthCase. Every expected figure is worked out by hand from the table of WealthCase.
 */
class NetWorthTest extends WealthCase
{
    public function test_gross_debts_and_net_wealth_are_those_worked_out_by_hand_for_each_perimeter(): void
    {
        // What Alice sees: her own and what is common. 1 700,00 + 431,79 on current accounts.
        $accessible = $this->wealth($this->alice);
        $this->assertSame([27290679, 1109660, 26181019, true], $this->sums($accessible));
        $this->assertSame([
            'checking' => ['Compte commun' => 43179, 'Courant Alice' => 170000],
            'savings' => ['Livret Alice' => 517500],
            'securities' => ['PEA exemple' => 1060000],
            'real_estate' => ['Maison exemple' => 25500000],
            'loan' => ['Prêt auto' => 355000, 'Prêt immobilier commun' => 754660],
        ], $this->made($accessible));
        $this->assertSame([213179, 517500, 0, 0, 1060000, 25500000, 0], array_column($accessible['assets'], 'cents'));
        $this->assertSame(['overdraft' => 0, 'loan' => 1109660], array_map(fn (array $class) => $class['cents'], $accessible['liabilities']));

        // What is private to her: 1 700,00 + 5 175,00 + 10 600,00 owned, her car loan owed.
        $private = $this->wealth($this->alice, 'private');
        $this->assertSame([1747500, 355000, 1392500, true], $this->sums($private));
        $this->assertSame(['checking' => ['Courant Alice' => 170000], 'savings' => ['Livret Alice' => 517500], 'securities' => ['PEA exemple' => 1060000], 'loan' => ['Prêt auto' => 355000]], $this->made($private));

        // What is common: 431,79 + 255 000,00 owned, the mortgage owed.
        $common = $this->wealth($this->alice, 'common');
        $this->assertSame([25543179, 754660, 24788519, true], $this->sums($common));
        $this->assertSame(['checking' => ['Compte commun' => 43179], 'real_estate' => ['Maison exemple' => 25500000], 'loan' => ['Prêt immobilier commun' => 754660]], $this->made($common));

        // Private and common never overlap, and together they are what she sees.
        $this->assertSame($this->sums($accessible), [$private['gross'] + $common['gross'], $private['debts'] + $common['debts'], $private['net'] + $common['net'], true]);
        $this->assertEqualsCanonicalizing(array_keys($accessible['elements']), [...array_keys($private['elements']), ...array_keys($common['elements'])]);
        $this->assertCount(7, $accessible['elements']);

        // Bob: 1 234,56 + 431,79 on current accounts, 7 777,77 of life insurance, the house; the mortgage alone.
        $this->assertSame([26444412, 754660, 25689752, true], $this->sums($this->wealth($this->bob)));
        $this->assertSame([901233, 0, 901233, true], $this->sums($this->wealth($this->bob, 'private')));
        // Carol, of another household: her account. The administrator, who holds nothing: nothing at all.
        $this->assertSame([999999, 0, 999999, true], $this->sums($this->wealth($this->carol)));
        $this->assertSame([[0, 0, 0, true], []], [$this->sums($this->wealth($this->admin)), $this->wealth($this->admin)['elements']]);
    }

    public function test_each_value_says_where_it_comes_from_and_on_which_day(): void
    {
        $state = $this->wealth($this->alice);
        $told = [];
        foreach ([...$state['assets'], ...$state['liabilities']] as $class) {
            foreach ($class['items'] as $item) {
                $told[$item['name']] = [$item['kind'], $item['origin'], $item['on']?->toDateString(), $item['estimated'], $item['unpaid']];
            }
        }
        $this->assertSame([
            'Compte commun' => ['account', 'balance', null, false, 0],
            'Courant Alice' => ['account', 'balance', null, false, 0],
            'Livret Alice' => ['account', 'balance', null, false, 0],
            // The last valuation of the day or before, with its day.
            'PEA exemple' => ['asset', 'valuation', '2026-04-30', false, 0],
            'Maison exemple' => ['asset', 'valuation', '2026-05-31', false, 0],
            // Observed on 30 April, less the payments of 10 May and 10 June: 4 550,00 − 1 000,00. Their split was worked out here: an estimate.
            'Prêt auto' => ['loan', 'updated', '2026-04-30', true, 0],
            // By the payments: a split worked out here, and the instalments of 5 May and 5 June wait.
            'Prêt immobilier commun' => ['loan', 'payments', null, true, 2],
        ], $told);
        // The same value as the loans page and the home page keep.
        $this->assertSame(355000, Overview::outstandingOn(Overview::read($this->auto, CarbonImmutable::today()), CarbonImmutable::today())['cents']);
        $this->assertSame(1109660, Overview::outstanding(null, CarbonImmutable::today())['cents']);

        // On the day observed, the car loan is what its lender said; the day before, what the payments say.
        $this->assertSame(['observed', 455000, 'payments', 450000], [
            $this->wealth($this->alice, 'private', '2026-04-30')['liabilities']['loan']['items'][0]['origin'], $this->wealth($this->alice, 'private', '2026-04-30')['debts'],
            $this->wealth($this->alice, 'private', '2026-04-29')['liabilities']['loan']['items'][0]['origin'], $this->wealth($this->alice, 'private', '2026-04-29')['debts'],
        ]);
    }

    public function test_the_balance_of_a_reading_is_the_balance_of_the_account_on_any_day(): void
    {
        // What a balance must leave out or take in: a line of the day of the opening balance, one before it,
        // a removed line, a line dated after today, an adjustment-free day, two lines of one day.
        $this->line($this->courant, '2025-12-31', -111);
        $this->line($this->courant, '2025-11-30', -222);
        $this->line($this->courant, '2026-02-10', -333)->delete();
        $this->line($this->courant, '2026-03-02', 555);
        // Written when the clock said July, and read now that it says June again: a line dated after today.
        $this->travelTo('2026-07-02 12:00');
        $this->line($this->courant, '2026-07-01', -44400);
        $this->travelTo('2026-06-15 12:00');
        $unknown = Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Sans solde initial']);
        $this->line($unknown, '2026-03-03', 777);

        $read = NetWorth::read('accessible', CarbonImmutable::today());
        $this->assertCount(4, $read['accounts']);
        foreach ($read['accounts'] as $account) {
            foreach (['2025-11-29', '2025-12-30', '2025-12-31', '2026-01-01', '2026-01-28', '2026-02-09', '2026-02-10', '2026-03-01', '2026-03-02', '2026-04-05', '2026-05-20', '2026-06-10', '2026-06-15'] as $day) {
                $this->assertSame($account->balanceOn(CarbonImmutable::parse($day)), NetWorth::balance($read, $account, $day), "{$account->name} on {$day}");
            }
        }
        // By hand: 1 700,00 + 5,55 for the current account; nothing known of the account without opening balance.
        $this->assertSame([170555, null, null], [
            NetWorth::balance($read, $this->courant, '2026-06-15'), NetWorth::balance($read, $this->courant, '2025-12-30'), NetWorth::balance($read, $unknown, '2026-06-15'),
        ]);
    }

    public function test_what_is_not_known_is_missing_and_never_counted_for_zero(): void
    {
        // An account without opening balance, an asset without valuation, and a loan whose observation is below what was repaid since.
        $unknown = Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Sans solde initial']);
        $this->line($unknown, '2026-03-03', 77700);
        $this->asset('Tableau sans valeur', AssetType::Other, '2026-02-01', false);
        $complete = $this->wealth($this->alice, 'private', '2026-01-31');
        $this->auto->addObservation(CarbonImmutable::parse('2026-05-01'), 60000);

        $state = $this->wealth($this->alice, 'private');
        $this->assertFalse($state['complete']);
        $this->assertSame(['Sans solde initial', 'Tableau sans valeur', 'Prêt auto'], $this->missing($state));
        $this->assertSame(['account', 'asset', 'loan'], array_column($state['missing'], 'kind'));
        $this->assertSame([
            'aucun solde initial n’est renseigné : son solde n’est pas connu',
            'aucune valorisation au 15/06/2026 ni avant : sa valeur n’est pas connue',
            'son capital restant dû est incohérent : plus de capital remboursé que le montant dont le calcul part',
        ], array_column($state['missing'], 'reason'));
        // The sums are those of what is known alone: 1 700,00 + 5 175,00 + 10 600,00 owned, and no debt that is known.
        $this->assertSame([1747500, 0, 1747500], [$state['gross'], $state['debts'], $state['net']]);
        $this->assertSame(['checking' => ['Courant Alice' => 170000], 'savings' => ['Livret Alice' => 517500], 'securities' => ['PEA exemple' => 1060000]], $this->made($state));
        // What is missing is part of the perimeter all the same.
        $this->assertCount(6, $state['elements']);

        // On 31 January the asset was not followed yet — neither counted nor missing —, and the loan was what the
        // payments said: only the account without opening balance was missing, as it was before any of this.
        $this->assertSame([['Sans solde initial'], [1957500, 600000, 1357500, false]], [$this->missing($complete), $this->sums($complete)]);
        // Before the opening balance of an account, its balance is not known either — and the reason says since when.
        $before = $this->wealth($this->alice, 'common', '2025-12-30');
        $this->assertSame([[0, 0, 0, false], ['Compte commun'], 'son solde n’est pas connu avant son solde initial du 31/12/2025'], [$this->sums($before), $this->missing($before), $before['missing'][0]['reason']]);
    }

    public function test_an_asset_is_valued_by_its_last_valuation_of_the_day_or_before_never_a_later_one(): void
    {
        $value = fn (string $on): array => $this->made($this->wealth($this->alice, 'private', $on))['securities'] ?? [];
        // Followed from 1 January, valued for the first time on 31 January: until then its value is not known.
        $this->assertSame([[], ['PEA exemple']], [$value('2026-01-30'), $this->missing($this->wealth($this->alice, 'private', '2026-01-30'))]);
        $this->assertSame(['PEA exemple' => 1000000], $value('2026-01-31'));
        // The valuation of 30 April is not known on 29 April.
        $this->assertSame([['PEA exemple' => 1000000], ['PEA exemple' => 1060000], ['PEA exemple' => 1060000]], [$value('2026-04-29'), $value('2026-04-30'), $value('2026-06-15')]);
        // Before it is followed, it is no part of the wealth: neither counted nor missing.
        $eve = $this->wealth($this->alice, 'private', '2025-12-31');
        $this->assertSame([[700000, 0, 700000, true], false], [$this->sums($eve), array_key_exists('asset:'.$this->pea->id, $eve['elements'])]);

        // A valuation added, corrected, then removed: the value follows, on its days only.
        $added = $this->pea->addValuation(CarbonImmutable::parse('2026-06-01'), 1100000);
        $this->assertSame([['PEA exemple' => 1060000], ['PEA exemple' => 1100000]], [$value('2026-05-31'), $value('2026-06-15')]);
        $this->pea->correctValuation($added, CarbonImmutable::parse('2026-06-10'), 990000);
        $this->assertSame([['PEA exemple' => 1060000], ['PEA exemple' => 990000]], [$value('2026-06-09'), $value('2026-06-10')]);
        $this->pea->removeValuation($added);
        $this->assertSame(['PEA exemple' => 1060000], $value('2026-06-15'));
        // Worth nothing is a value: counted, for zero, and not missing.
        $this->pea->addValuation(CarbonImmutable::parse('2026-06-12'), 0);
        $this->assertSame([['PEA exemple' => 0], [], [687500, 355000, 332500, true]], [$value('2026-06-15'), $this->missing($this->wealth($this->alice, 'private')), $this->sums($this->wealth($this->alice, 'private'))]);

        // Archived from 1 June: part of the wealth until 31 May, then neither counted nor missing; brought back, it counts again.
        $this->maison->archive(CarbonImmutable::parse('2026-06-01'));
        $this->assertSame([[25543179, 754660, 24788519, true], [43179, 754660, -711481, true]], [$this->sums($this->wealth($this->alice, 'common', '2026-05-31')), $this->sums($this->wealth($this->alice, 'common'))]);
        $this->assertSame([], $this->missing($this->wealth($this->alice, 'common')));
        $this->maison->reactivate();
        $this->assertSame([25543179, 754660, 24788519, true], $this->sums($this->wealth($this->alice, 'common')));
    }

    public function test_an_overdraft_is_a_debt_counted_once_and_the_net_wealth_may_be_negative(): void
    {
        // Bob spends 2 000,00 he does not have: 1 234,56 − 2 000,00 = − 765,44.
        $this->actingAs($this->bob);
        $this->line($this->bobCourant, '2026-06-01', -200000);
        $private = $this->wealth($this->bob, 'private');
        // The overdraft is owed, and nothing is taken off what is owned: 7 777,77 − 765,44.
        $this->assertSame([777777, 76544, 701233, true], $this->sums($private));
        $this->assertSame(['life_insurance' => ['Assurance-vie de Bob' => 777777], 'overdraft' => ['Courant Bob' => 76544]], $this->made($private));
        $this->assertSame(['balance', 'account'], [$private['liabilities']['overdraft']['items'][0]['origin'], $private['liabilities']['overdraft']['items'][0]['kind']]);
        // The day before, the account was owned.
        $this->assertSame([901233, 0, 901233, true], $this->sums($this->wealth($this->bob, 'private', '2026-05-31')));

        // Without his life insurance, he owes more than he owns: a negative net wealth is a wealth, and a complete one.
        $this->bobVie->archive(CarbonImmutable::parse('2026-06-10'));
        $this->assertSame([0, 76544, -76544, true], $this->sums($this->wealth($this->bob, 'private')));
        // With what is common: 431,79 + 255 000,00 owned; 765,44 + 7 546,60 owed.
        $this->assertSame([25543179, 831204, 24711975, true], $this->sums($this->wealth($this->bob)));
    }

    public function test_the_history_gives_the_end_of_each_month_and_of_each_year_and_says_what_is_incomplete(): void
    {
        $this->actingAs($this->alice);
        $read = NetWorth::read('accessible', CarbonImmutable::today());
        DB::enableQueryLog();
        $history = NetWorth::history($read, CarbonImmutable::today());
        $evolution = NetWorth::evolution(NetWorth::on($read, CarbonImmutable::parse('2026-05-31')), NetWorth::on($read, CarbonImmutable::today()));
        // One reading answers for every day: nothing is read again, whatever the number of accounts and of months.
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $points = fn (array $states): array => array_map(fn (array $state) => [$state['day']->toDateString(), $state['gross'], $state['debts'], $state['net'], $state['complete']], $states);
        $this->assertSame([
            // Before the end of 2025 no balance is known: nothing is counted, and it is said.
            ['2025-06-30', 0, 0, 0, false], ['2025-07-31', 0, 0, 0, false], ['2025-08-31', 0, 0, 0, false], ['2025-09-30', 0, 0, 0, false],
            ['2025-10-31', 0, 0, 0, false], ['2025-11-30', 0, 0, 0, false],
            // 2 000,00 + 5 000,00 + 3 000,00: neither asset nor loan yet.
            ['2025-12-31', 1000000, 0, 1000000, true],
            // 4 500,00 + 5 075,00 + 3 000,00 + 10 000,00 + 250 000,00; 10 000,00 + 6 000,00 owed.
            ['2026-01-31', 27257500, 1600000, 25657500, true],
            // 4 000,00 + 5 075,00 + 2 143,93 + 260 000,00; 9 185,60 + 5 500,00.
            ['2026-02-28', 27121893, 1468560, 25653333, true],
            // 3 200,00 + 5 375,00 + 1 287,86 + 260 000,00; 8 367,80 + 5 000,00.
            ['2026-03-31', 26986286, 1336780, 25649506, true],
            // 2 700,00 + 5 375,00 + 431,79 + 10 600,00 + 250 000,00; 7 546,60 + 4 550,00 observed.
            ['2026-04-30', 26910679, 1209660, 25701019, true],
            // 2 200,00 + 5 175,00 + 431,79 + 10 600,00 + 255 000,00; 7 546,60 + 4 050,00.
            ['2026-05-31', 27340679, 1159660, 26181019, true],
            ['2026-06-15', 27290679, 1109660, 26181019, true],
        ], $points($history['months']));
        $this->assertSame([3, 3, 7, 7], [count($history['months'][0]['missing']), count($history['months'][0]['elements']), count($history['months'][7]['elements']), count($history['months'][12]['elements'])]);
        // Each year from the first one a balance or a valuation is known for, then the day studied.
        $this->assertSame([['2025-12-31', 1000000, 0, 1000000, true], ['2026-06-15', 27290679, 1109660, 26181019, true]], $points($history['years']));

        // Studied on a day of the past, the history ends on that day and starts twelve months before its month.
        $past = NetWorth::history($read, CarbonImmutable::parse('2026-02-28'));
        $this->assertSame(['2025-02-28', '2026-01-31', '2026-02-28'], [$past['months'][0]['day']->toDateString(), $past['months'][11]['day']->toDateString(), $past['months'][12]['day']->toDateString()]);
        $this->assertSame([['2025-12-31', 1000000, 0, 1000000, true], ['2026-02-28', 27121893, 1468560, 25653333, true]], $points($past['years']));
        $this->assertCount(13, $past['months']);

        // From 31 May to 15 June: an instalment of 500,00 without interest left the account and the debt alike.
        $this->assertSame([
            'bank' => ['first' => 780679, 'second' => 730679, 'change' => -50000],
            'other' => ['first' => 26560000, 'second' => 26560000, 'change' => 0],
            'gross' => ['first' => 27340679, 'second' => 27290679, 'change' => -50000],
            'overdraft' => ['first' => 0, 'second' => 0, 'change' => 0],
            'loan' => ['first' => 1159660, 'second' => 1109660, 'change' => -50000],
            'debts' => ['first' => 1159660, 'second' => 1109660, 'change' => -50000],
            'net' => ['first' => 26181019, 'second' => 26181019, 'change' => 0],
        ], $evolution['rows']);
        $this->assertSame([true, []], [$evolution['comparable'], $evolution['reasons']]);
    }

    public function test_two_days_are_said_not_directly_comparable_when_one_is_incomplete_or_the_perimeter_changed(): void
    {
        $this->actingAs($this->alice);
        $read = NetWorth::read('accessible', CarbonImmutable::today());
        $between = fn (string $first, string $second, ?array $again = null): array => NetWorth::evolution(NetWorth::on($again ?? $read, CarbonImmutable::parse($first)), NetWorth::on($again ?? $read, CarbonImmutable::parse($second)));

        // Since the end of 2025 two assets were followed and two loans taken: the figures are given, and the reason too.
        $year = $between('2025-12-31', '2026-06-15');
        $this->assertSame([false, ['présent(s) au 15/06/2026 et pas au 31/12/2025 : Maison exemple, PEA exemple, Prêt auto, Prêt immobilier commun']], [$year['comparable'], $year['reasons']]);
        // 2 131,79 + 5 175,00 against 10 000,00 of balances; the assets, the debts, and the net wealth.
        $this->assertSame([-269321, 26560000, 1109660, 25181019], [$year['rows']['bank']['change'], $year['rows']['other']['change'], $year['rows']['debts']['change'], $year['rows']['net']['change']]);
        foreach ([$year, $between('2026-01-31', '2026-06-15'), $between('2026-03-31', '2026-04-30')] as $evolution) {
            // The change of the net wealth is always the change of what is owned less the change of what is owed.
            $rows = $evolution['rows'];
            $this->assertSame($rows['net']['change'], $rows['bank']['change'] + $rows['other']['change'] - $rows['debts']['change']);
            $this->assertSame([$rows['gross']['change'], $rows['debts']['change']], [$rows['bank']['change'] + $rows['other']['change'], $rows['overdraft']['change'] + $rows['loan']['change']]);
        }
        // Between two days of the same perimeter, both complete: comparable.
        $this->assertTrue($between('2026-01-31', '2026-06-15')['comparable']);

        // A day when no balance is known at all is unknown: not comparable, whatever the other day.
        $early = $between('2025-11-30', '2025-12-31');
        $this->assertSame([false, ['le patrimoine au 30/11/2025 est inconnu : aucun des 3 élément(s) n’a de valeur connue']], [$early['comparable'], $early['reasons']]);
        // What the three accounts are part of has no sum on that day — never a zero (INV-16) —, so no change is worked
        // out: their balances, what is owned, what is owed — a balance that is not known may be an overdraft — and the
        // net wealth. No other asset and no loan existed yet: zero, exactly. The other day keeps its 10 000,00 of balances.
        $this->assertSame([
            'bank' => ['first' => null, 'second' => 1000000, 'change' => null],
            'other' => ['first' => 0, 'second' => 0, 'change' => 0],
            'gross' => ['first' => null, 'second' => 1000000, 'change' => null],
            'overdraft' => ['first' => null, 'second' => 0, 'change' => null],
            'loan' => ['first' => 0, 'second' => 0, 'change' => 0],
            'debts' => ['first' => null, 'second' => 0, 'change' => null],
            'net' => ['first' => null, 'second' => 1000000, 'change' => null],
        ], $early['rows']);

        // An asset archived in between has left the perimeter; an asset without valuation makes its day incomplete.
        $this->pea->archive(CarbonImmutable::parse('2026-06-01'));
        $this->asset('Tableau sans valeur', AssetType::Other, '2026-06-05', false);
        $left = $between('2026-05-31', '2026-06-15', NetWorth::read('accessible', CarbonImmutable::today()));
        $this->assertSame([false, [
            'le patrimoine au 15/06/2026 est incomplet : 1 élément(s) manquant(s)',
            'présent(s) au 15/06/2026 et pas au 31/05/2026 : Tableau sans valeur',
            'présent(s) au 31/05/2026 et plus au 15/06/2026 : PEA exemple',
        ]], [$left['comparable'], $left['reasons']]);
        // 10 600,00 of securities left with the asset: the other values go from 265 600,00 to 255 000,00.
        $this->assertSame(['first' => 26560000, 'second' => 25500000, 'change' => -1060000], $left['rows']['other']);
    }

    public function test_nothing_is_counted_twice_an_account_a_loan_and_an_instalment_each_count_once(): void
    {
        // 1 000,00 are paid into the joint account on 1 May: 1 431,79.
        $this->line($this->joint, '2026-05-01', 100000);
        $before = $this->wealth($this->alice);
        // A savings account is in the wealth by its balance, once: the class holds it alone, and what is owned is the
        // sum of the balances and of the values — no account is an asset valued by hand, no loan is on both sides.
        $this->assertSame(['Livret Alice' => 517500], $this->made($before)['savings']);
        $this->assertSame(170000 + 143179 + 517500 + 1060000 + 25500000, $before['gross']);
        $this->assertSame(754660 + 355000, $before['debts']);
        $this->assertSame([2, 2], [Asset::query()->count(), count($before['liabilities']['loan']['items'])]);
        $this->assertSame(['account', 'account', 'account', 'asset', 'asset', 'loan', 'loan'], array_map(fn (string $key) => explode(':', $key)[0], array_keys($before['elements'])));

        // The fourth instalment of the mortgage is paid: 856,07 leave the joint account — 824,63 of principal, 31,44 of interest.
        $paid = $this->line($this->joint, '2026-05-05', -85607, 'Ope');
        $this->immo->match($this->instalment($this->immo, 4), $paid);
        $after = $this->wealth($this->alice);
        // The balance goes down by what was paid, the debt by the principal alone, the net wealth by the interest.
        $this->assertSame([-85607, -82463, -3144], [$after['gross'] - $before['gross'], $after['debts'] - $before['debts'], $after['net'] - $before['net']]);
        $this->assertSame([27305072, 1027197, 26277875, true], $this->sums($after));
        // Until the payment is set against its instalment, the debt does not move: the line alone leaves the balance.
        $this->immo->unmatch($this->instalment($this->immo, 4));
        $this->assertSame([27305072, 1109660], [$this->wealth($this->alice)['gross'], $this->wealth($this->alice)['debts']]);

        // Paid from an account that does not hold it, an instalment makes an overdraft — owed, and counted once: the
        // joint account held 575,72 and 856,07 leave it. Nothing is owned there any more, and 280,35 are owed.
        $this->line($this->joint, '2026-06-05', -85607, 'Ope');
        $short = $this->wealth($this->alice, 'common');
        $this->assertSame([[25500000, 754660 + 28035, 25500000 - 754660 - 28035, true], ['Compte commun' => 28035]], [$this->sums($short), $this->made($short)['overdraft']]);
        $this->assertArrayNotHasKey('checking', $this->made($short));
    }

    public function test_a_transfer_to_savings_changes_neither_the_wealth_nor_any_total_of_the_analyses(): void
    {
        $period = Period::year(2026);
        $totals = Analysis::totals($period, null);
        $before = $this->wealth($this->alice);

        Transfer::between($this->courant, $this->livret, 40000, CarbonImmutable::parse('2026-06-12'), 'Opt');
        $after = $this->wealth($this->alice);
        // 400,00 moved from one class to the other: what is owned, what is owed and the net wealth do not move.
        $this->assertSame($this->sums($before), $this->sums($after));
        $this->assertSame([['Compte commun' => 43179, 'Courant Alice' => 130000], ['Livret Alice' => 557500]], [$this->made($after)['checking'], $this->made($after)['savings']]);
        // It stays a transfer: neither income nor expense, and no total of the analyses moves.
        $this->assertSame($totals, Analysis::totals($period, null));
    }

    public function test_a_valuation_changes_no_total_of_the_analyses_no_available_cash_and_no_line_of_the_register(): void
    {
        $period = Period::year(2026);
        $read = fn (): array => [
            Analysis::totals($period, null), Analysis::liquidity(CarbonImmutable::today(), null)['total'], Analysis::liquidity(CarbonImmutable::today(), null)['unknown'],
            $this->courant->balanceOn(), $this->livret->balanceOn(), $this->joint->balanceOn(), Transaction::withTrashed()->count(),
        ];
        [$figures, $register, $before] = [$read(), $this->register(), $this->wealth($this->alice)];

        // The securities gain 5 000,00, the house loses 20 000,00, and a new asset is followed and valued.
        $this->pea->addValuation(CarbonImmutable::parse('2026-06-10'), 1560000);
        $corrected = $this->maison->addValuation(CarbonImmutable::parse('2026-06-10'), 25500000);
        $this->maison->correctValuation($corrected, CarbonImmutable::parse('2026-06-10'), 23500000);
        $this->asset('Parts sociales', AssetType::Investment, '2026-06-01', false, ['2026-06-01' => 300000])->archive(CarbonImmutable::today());

        // The wealth follows: + 5 000,00 − 20 000,00; the asset archived today is no longer counted.
        $after = $this->wealth($this->alice);
        $this->assertSame([$before['gross'] + 500000 - 2000000, $before['debts']], [$after['gross'], $after['debts']]);
        // Nothing else does: no income, no expense, no cash, no balance, and not one line more or changed in the register.
        $this->assertSame($figures, $read());
        $this->assertSame($register, $this->register());
    }

    public function test_a_line_dated_after_today_and_a_removed_line_do_not_count(): void
    {
        $before = $this->sums($this->wealth($this->alice));
        // Written when the clock said 20 June, and read now that it says 15 June again: a line dated after today.
        $this->travelTo('2026-06-20 12:00');
        $this->line($this->courant, '2026-06-16', -99900);
        $this->travelTo('2026-06-15 12:00');
        $this->assertSame(1, Transaction::query()->futureDated()->count());
        $removed = $this->line($this->livret, '2026-06-01', 88800);
        $removed->delete();
        $this->assertSame($before, $this->sums($this->wealth($this->alice)));
        // A day to come reads as today: nothing of the future is counted, and the day told is today.
        $this->actingAs($this->alice);
        $later = NetWorth::on(NetWorth::read('accessible', CarbonImmutable::today()), CarbonImmutable::parse('2026-12-31'));
        $this->assertSame(['2026-06-15', $before], [$later['day']->toDateString(), $this->sums($later)]);
        // Restored, the line counts again.
        $removed->restore();
        $this->assertSame($before[0] + 88800, $this->wealth($this->alice)['gross']);
    }

    public function test_reading_the_wealth_asks_the_database_the_same_number_of_questions_whatever_the_register_holds(): void
    {
        $this->actingAs($this->alice);
        $questions = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read = NetWorth::read('accessible', CarbonImmutable::today());
            NetWorth::history($read, CarbonImmutable::today());
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        // Accounts, their movements in one grouped reading, assets, their valuations, loans, and three readings for each of the two loans.
        $this->assertSame(11, $before = $questions());

        // Three more accounts, each with lines over many months, and three more assets with valuations.
        foreach (['Compte A', 'Compte B', 'Compte C'] as $at => $name) {
            $account = Account::factory()->ownedBy($this->alice)->opening(1000, '2025-06-30')->create(['name' => $name, 'type' => $at === 0 ? AccountType::Savings : AccountType::Checking]);
            foreach (['2025-07-15', '2025-09-15', '2025-12-15', '2026-02-15', '2026-04-15', '2026-06-01'] as $on) {
                $this->line($account, $on, 100);
            }
            $this->asset("Actif {$name}", AssetType::Other, '2025-07-01', false, ['2025-07-01' => 5000, '2026-03-01' => 6000]);
        }
        $this->assertSame($before, $questions());
        // 3 × (10,00 + 6 × 1,00) of balances and 3 × 60,00 of values more.
        $this->assertSame(27290679 + 3 * 1600 + 3 * 6000, $this->wealth($this->alice)['gross']);
    }
}
