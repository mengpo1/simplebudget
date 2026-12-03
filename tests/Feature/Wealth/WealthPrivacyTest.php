<?php

namespace Tests\Feature\Wealth;

use App\Enums\AccountType;
use App\Enums\AssetType;
use App\Livewire\Dashboard;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Loan;
use App\Models\User;
use App\Wealth\NetWorth;
use App\Wealth\Savings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Who reads what of the wealth (INV-18, AD-024, C1): an asset private to a person is theirs alone —
 * the other member of the household, another household, the administrator and a visitor see no
 * name, no amount, no valuation, no history and no identifier of it, in no total, list, chart or
 * tile, and reach it by no action whatever identifier is sent. What is common to a household is the
 * same for each of its members, who all decide about it, each in their name; it stays with the
 * household when a member leaves, and whoever arrives reads it whole. And nothing a person reads
 * moves when somebody else adds something private.
 */
class WealthPrivacyTest extends WealthCase
{
    private Asset $secret;

    private AssetValuation $first;

    private AssetValuation $last;

    /**
     * Alice's own asset, with figures found nowhere else: 4 321,09 at the end of February, 3 987,65
     * at the end of May. With it she owns 272 906,79 + 3 987,65 = 276 894,44 and her net wealth is
     * 261 810,19 + 3 987,65 = 265 797,84; of what is private to her, 21 462,65 and 17 912,65.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = $this->asset('Collection secrète', AssetType::Other, '2026-02-01', false, ['2026-02-28' => 432109, '2026-05-31' => 398765]);
        $this->first = AssetValuation::query()->where('asset_id', $this->secret->id)->where('valued_on', '2026-02-28')->sole();
        $this->last = AssetValuation::query()->where('asset_id', $this->secret->id)->where('valued_on', '2026-05-31')->sole();
    }

    /**
     * The home page of a person; what the address asks for is always said (a component under test
     * keeps the address of the one before).
     *
     * @param  array<string, string>  $query
     */
    private function home(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Dashboard::class);
    }

    /**
     * What a page says, without its markup: identifiers, keys and the state of the component are
     * left out. Amounts keep their own spaces, which are not those of the layout.
     */
    private function text(Testable $page): string
    {
        return trim((string) preg_replace('/[ \t\r\n]+/', ' ', strip_tags($page->html())));
    }

    /**
     * Everything a person reads of the wealth, perimeter by perimeter: the sums, what they are made
     * of, what is missing, the history, a comparison, the savings, the page as it is printed — and
     * their home page.
     *
     * @return array<string, mixed>
     */
    private function reads(User $reader): array
    {
        $today = CarbonImmutable::today();
        $all = [];
        foreach (['accessible', 'private', 'common'] as $scope) {
            $this->actingAs($reader);
            $read = NetWorth::read($scope, $today);
            $state = NetWorth::on($read, $today);
            $history = NetWorth::history($read, $today);
            $savings = Savings::of($read, $today);
            $all[$scope] = [
                'sums' => $this->sums($state), 'made' => $this->made($state), 'missing' => $this->missing($state), 'elements' => array_values($state['elements']),
                'months' => array_map($this->sums(...), $history['months']), 'years' => array_map($this->sums(...), $history['years']),
                'evolution' => NetWorth::evolution(NetWorth::on($read, CarbonImmutable::parse('2026-01-31')), $state)['rows'],
                'savings' => [$savings['total'], $savings['unknown'], array_column($savings['years'], 'total'), array_column($savings['months'], 'total')],
                'page' => $this->text($this->page($reader, ['perimetre' => $scope])),
            ];
        }
        $all['home'] = $this->text($this->home($reader));

        return $all;
    }

    public function test_a_private_asset_is_its_holders_alone(): void
    {
        $stored = $this->stored();
        $register = $this->register();
        // What would give it away: its name, its valuations, the sums it is part of as a page prints them, its identifiers —
        // and what else is private to Alice.
        $secrets = ['Collection secrète', $this->euros('4 321,09'), $this->euros('3 987,65'), $this->euros('276 894,44'), $this->euros('265 797,84'),
            $this->secret->id, $this->first->id, $this->last->id, 'PEA exemple', 'Courant Alice', 'Livret Alice', 'Prêt auto', $this->euros('10 600,00'), $this->pea->id];
        $hers = [$this->euros('21 462,65'), $this->euros('17 912,65')];
        // Alice's page holds each of them: everything she sees with the asset open, then what is private to her.
        $shown = $this->page($this->alice, ['actif' => $this->secret->id])->assertSee('Collection secrète — valorisations');
        foreach ($secrets as $secret) {
            $shown->assertSee($secret, false);
        }
        $this->page($this->alice, ['perimetre' => 'private'])->assertSeeInOrder(['Patrimoine brut', $hers[0], 'Patrimoine net', $hers[1]]);
        $this->home($this->alice)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('265 797,84')]);
        $this->assertSame([[27689444, 1109660, 26579784, true], [2146265, 355000, 1791265, true]], [$this->sums($this->wealth($this->alice)), $this->sums($this->wealth($this->alice, 'private'))]);

        $inHousehold = User::factory()->admin()->inHousehold($this->household)->create(['name' => 'Eve Admin']);
        // What each of the others reads, worked out by hand: Bob 1 234,56 + 7 777,77 of his own and 431,79 + 255 000,00
        // in common, less the 7 546,60 of the joint loan; Carol her account; the administrator nothing; an administrator
        // who is a member of the household, what is common alone.
        $theirs = [
            [$this->bob, ['Assurance-vie de Bob', 'Maison exemple'], 3, ['accessible' => [26444412, 754660, 25689752, true], 'private' => [901233, 0, 901233, true], 'common' => [25543179, 754660, 24788519, true]]],
            [$this->carol, [], 0, ['accessible' => [999999, 0, 999999, true], 'private' => [999999, 0, 999999, true], 'common' => [0, 0, 0, true]]],
            [$this->admin, [], 0, ['accessible' => [0, 0, 0, true], 'private' => [0, 0, 0, true], 'common' => [0, 0, 0, true]]],
            [$inHousehold, ['Maison exemple'], 2, ['accessible' => [25543179, 754660, 24788519, true], 'private' => [0, 0, 0, true], 'common' => [25543179, 754660, 24788519, true]]],
        ];
        foreach ($theirs as [$other, $names, $valuations, $sums]) {
            $this->actingAs($other);
            // Nothing is read: neither the asset, nor a valuation, nor anything held by Alice.
            $this->assertSame([null, null, null, 0, 0], [Asset::query()->find($this->secret->id), AssetValuation::query()->find($this->first->id), AssetValuation::query()->find($this->last->id),
                AssetValuation::query()->where('asset_id', $this->secret->id)->count(), Asset::query()->where('user_id', $this->alice->id)->count()]);
            $this->assertSame([$names, $valuations], [Asset::query()->orderBy('name')->pluck('name')->all(), AssetValuation::query()->count()]);
            // No sum, no element and no point of any history holds it, in any perimeter.
            foreach ($sums as $scope => $expected) {
                $this->actingAs($other);
                $read = NetWorth::read($scope, CarbonImmutable::today());
                $state = NetWorth::on($read, CarbonImmutable::today());
                $this->assertSame($expected, $this->sums($state), "{$other->name}, {$scope}");
                $history = NetWorth::history($read, CarbonImmutable::today());
                foreach ([$state, ...$history['months'], ...$history['years'], NetWorth::on($read, CarbonImmutable::parse('2026-02-28'))] as $point) {
                    $this->assertArrayNotHasKey('asset:'.$this->secret->id, $point['elements']);
                    $this->assertNotContains('Collection secrète', [...$point['elements'], ...$this->missing($point)]);
                    $this->assertSame([], array_intersect(['PEA exemple', 'Courant Alice', 'Livret Alice', 'Prêt auto'], $point['elements']));
                }
                $this->assertSame([], array_values(array_filter($read['assets']->modelKeys(), fn (string $id) => in_array($id, [$this->secret->id, $this->pea->id], true))));
            }

            // The page — each perimeter, each day, the asset asked for by its identifier or not — and the home page: not a
            // word, a figure or an identifier of it.
            $pages = [$this->home($other), $this->home($other, ['comptes' => $this->courant->id])];
            foreach (['accessible', 'private', 'common'] as $scope) {
                foreach ([[], ['actif' => $this->secret->id], ['date' => '2026-02-28'], ['compare' => '2026-02-28', 'actif' => $this->pea->id]] as $query) {
                    $pages[] = $this->page($other, ['perimetre' => $scope] + $query);
                }
            }
            foreach ($pages as $page) {
                foreach ([...$secrets, ...$hers] as $secret) {
                    $page->assertDontSee($secret, false);
                }
            }
            // Asked for by its identifier, the page answers what it answers for an identifier that names nothing, and for none:
            // the same words, and of the identifier sent, no more than what was sent.
            $unknown = (string) Str::uuid();
            $this->assertSame([$this->text($this->page($other)), $this->text($this->page($other))], [$this->text($this->page($other, ['actif' => $this->secret->id])), $this->text($this->page($other, ['actif' => $unknown]))]);
            $sent = fn (string $id): int => substr_count((string) $this->actingAs($other)->get('/patrimoine?actif='.$id)->assertOk()->assertSee('<h1>Patrimoine</h1>', false)
                ->assertDontSee('secrète')->assertDontSee($this->first->id)->assertDontSee($this->last->id)->assertDontSee($this->pea->id)->assertDontSee($this->euros('3 987,65'))->getContent(), $id);
            $this->assertSame($sent($unknown), $sent($this->secret->id));
            $this->page($other, ['actif' => $this->secret->id])->assertSee('Actifs hors comptes bancaires')->assertDontSee('— valorisations')
                ->call('open', $this->secret->id)->assertDontSee('— valorisations')->assertDontSee('Collection')
                ->set('openId', $this->secret->id)->assertDontSee('— valorisations')->assertDontSee("Historique de l'actif", false);

            // Every action, with the identifiers of the asset and of its valuations: not found.
            foreach ([['startEditing', [$this->secret->id]], ['saveValuation', [$this->secret->id]], ['startValuing', [$this->first->id]], ['removeValuation', [$this->last->id]],
                ['archive', [$this->secret->id]], ['reactivate', [$this->secret->id]]] as [$action, $arguments]) {
                $this->page($other)->set(['valuation.on' => '2026-06-01', 'valuation.value' => '1'])->call($action, ...$arguments)->assertNotFound();
            }
            // Forged state, as a browser may send it: the asset said to be the one corrected, the valuation said to be the one corrected.
            $this->page($other)->set(['editing' => $this->secret->id, 'form.name' => 'Pris', 'form.type' => 'other', 'form.sharing' => 'private', 'form.followed_from' => '2026-02-01'])->call('save')->assertNotFound();
            $this->page($other)->set(['valuingId' => $this->first->id, 'valuation.on' => '2026-03-01', 'valuation.value' => '1'])->call('saveValuation', $this->secret->id)->assertNotFound();
            // A valuation of hers said to be one of an asset they do see: the same answer.
            $own = $names === [] ? null : Asset::query()->where('name', $names[0])->sole();
            if ($own !== null) {
                $this->page($other)->set(['valuingId' => $this->first->id, 'valuation.on' => '2026-03-01', 'valuation.value' => '1'])->call('saveValuation', $own->id)->assertNotFound();
            }

            // And the rules themselves answer "not found", whoever calls them.
            $this->actingAs($other);
            $writes = [
                fn () => $this->secret->amend('Pris', AssetType::Other, CarbonImmutable::parse('2026-02-01')),
                fn () => $this->secret->addValuation(CarbonImmutable::parse('2026-06-01'), 1),
                fn () => $this->secret->correctValuation($this->first, CarbonImmutable::parse('2026-02-28'), 1),
                fn () => $this->secret->removeValuation($this->last),
                fn () => $this->secret->archive(CarbonImmutable::today()),
                fn () => $this->secret->reactivate(),
            ];
            if ($own !== null) {
                $writes[] = fn () => $own->correctValuation($this->first, CarbonImmutable::parse('2026-06-01'), 1);
                $writes[] = fn () => $own->removeValuation($this->last);
            }
            foreach ($writes as $write) {
                $this->assertSame(Asset::NOT_FOUND, $this->refusal($write));
            }
        }

        // Nothing was changed by any of them, and Alice reads her asset as she left it.
        $this->assertSame([$stored, $register, 4], [$this->stored(), $this->register(), DB::table('assets')->count()]);
        $this->assertSame([[27689444, 1109660, 26579784, true], 3], [$this->sums($this->wealth($this->alice)), count($this->history($this->secret))]);

        // A visitor is sent to the sign-in page; without anybody signed in, nothing is read and nothing is written.
        $this->app['auth']->forgetGuards();
        $this->get('/patrimoine?actif='.$this->secret->id)->assertRedirect('/login');
        $nobody = NetWorth::on(NetWorth::read('accessible', CarbonImmutable::today()), CarbonImmutable::today());
        $this->assertSame([0, 0, [0, 0, 0, true], [], ['private' => 'Privé']], [Asset::query()->count(), AssetValuation::query()->count(), $this->sums($nobody), $nobody['elements'], NetWorth::scopes()]);
        $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->secret->archive(CarbonImmutable::today())));
        $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->secret->removeValuation($this->first)));
        $refused = false;
        try {
            Asset::open('Pris', AssetType::Other, CarbonImmutable::today(), false);
        } catch (AuthorizationException) {
            $refused = true;
        }
        $this->assertTrue($refused);
        $this->assertSame($stored, $this->stored());
    }

    public function test_what_somebody_else_adds_in_private_changes_nothing_a_person_reads(): void
    {
        $alice = $this->reads($this->alice);
        $carol = $this->reads($this->carol);
        // What Alice reads, by hand (WealthCase, and the asset of this class): the three perimeters add up, so that no
        // difference between two of her sums is anything else than what she sees herself.
        $this->assertSame([[27689444, 1109660, 26579784, true], [2146265, 355000, 1791265, true], [25543179, 754660, 24788519, true]], array_column([$alice['accessible'], $alice['private'], $alice['common']], 'sums'));
        $this->assertStringContainsString($this->euros('265 797,84'), $alice['home']);
        $this->assertStringContainsString($this->euros('276 894,44'), $alice['accessible']['page']);

        // Bob adds things of his own: an asset valued 9 876,54, a savings account of 2 222,22 that received 111,11, a loan of
        // 4 000,00 on his current account, and 2 000,00 spent from that account — 765,44 overdrawn.
        $this->actingAs($this->bob);
        $this->asset('Œuvre de Bob', AssetType::Other, '2026-04-01', false, ['2026-04-30' => 987654]);
        $savings = Account::factory()->ownedBy($this->bob)->opening(222222, '2025-12-31')->create(['name' => 'Livret Bob', 'type' => AccountType::Savings]);
        $this->line($savings, '2026-03-03', 11111, 'Opr');
        Loan::open($this->bobCourant, $this->terms(['name' => 'Prêt de Bob', 'principal_cents' => 400000, 'started_on' => '2026-06-05', 'rate_milli_percent' => 0, 'first_due_on' => '2026-07-05']));
        $this->line($this->bobCourant, '2026-06-02', -200000, 'Ops');
        // And so do people who share nothing with her.
        $this->actingAs($this->carol);
        $this->asset('Bien de Carol', AssetType::RealEstate, '2026-01-01', false, ['2026-01-01' => 555555]);
        $this->actingAs($this->admin);
        $this->asset('Bien de Dana', AssetType::Investment, '2026-01-01', false, ['2026-01-01' => 111111]);

        // Bob's own wealth did change: 7 777,77 + 9 876,54 + 2 333,33 owned; 4 000,00 + 765,44 owed.
        $this->assertSame([[1998764, 476544, 1522220, true], [27541943, 1231204, 26310739, true]], [$this->sums($this->wealth($this->bob, 'private')), $this->sums($this->wealth($this->bob))]);
        $this->assertSame([[1555554, 0, 1555554, true], [111111, 0, 111111, true]], [$this->sums($this->wealth($this->carol)), $this->sums($this->wealth($this->admin))]);

        // Nothing Alice reads moved: not a sum, an element, a point of a history, a line of a page, the tile of her home page.
        $again = $this->reads($this->alice);
        $this->assertSame($alice, $again);
        // Her three perimeters still add up: what she sees less what is private to her is what is common, to the cent —
        // no difference between two of her sums holds anything of Bob's.
        foreach ([0, 1, 2] as $sum) {
            $this->assertSame($again['common']['sums'][$sum], $again['accessible']['sums'][$sum] - $again['private']['sums'][$sum]);
        }
        // And what is common to the household is the same for Bob as for her — sums, elements, history, savings, page.
        $bob = $this->reads($this->bob);
        $this->assertSame($alice['common'], $bob['common']);
        $this->assertSame([25543179, 754660, 24788519, true], $bob['common']['sums']);
        $this->assertSame(['Compte commun', 'Maison exemple', 'Prêt immobilier commun'], $bob['common']['elements']);
        // What Bob sees less what is private to him is what is common, and nothing of Alice's.
        $this->assertSame([27541943 - 1998764, 1231204 - 476544], [$bob['common']['sums'][0], $bob['common']['sums'][1]]);
        foreach (['Collection secrète', 'PEA exemple', 'Courant Alice', 'Livret Alice', 'Prêt auto', $this->euros('3 987,65'), $this->euros('265 797,84')] as $hers) {
            foreach ([$bob['accessible']['page'], $bob['private']['page'], $bob['common']['page'], $bob['home']] as $text) {
                $this->assertStringNotContainsString($hers, $text);
            }
        }
        foreach (['Œuvre de Bob', 'Livret Bob', 'Prêt de Bob', 'Assurance-vie de Bob', 'Courant Bob', $this->euros('9 876,54'), 'Bien de Carol', 'Bien de Dana'] as $notHers) {
            $this->assertStringContainsString('Patrimoine net', $alice['accessible']['page']);
            foreach ([$alice['accessible']['page'], $alice['private']['page'], $alice['common']['page'], $alice['home']] as $text) {
                $this->assertStringNotContainsString($notHers, $text);
            }
        }
        $this->assertStringContainsString('Œuvre de Bob', $bob['private']['page']);

        // Carol reads what she had and what she added, and nothing of another household.
        $after = $this->reads($this->carol);
        $this->assertSame([[1555554, 0, 1555554, true], $carol['common']], [$after['accessible']['sums'], $after['common']]);
        $this->assertStringNotContainsString('Maison exemple', $after['accessible']['page']);
    }

    public function test_a_common_asset_is_read_and_decided_by_the_members_and_stays_with_the_household(): void
    {
        $house = $this->maison->id;
        // Bob reads the house Alice entered, among what he sees and what is common — not among what is private to him —,
        // with everything that was decided about it.
        $this->page($this->bob)->assertSeeInOrder(['Immobilier', $this->euros('255 000,00'), 'Maison exemple', 'valorisation du 31/05/2026']);
        $this->page($this->bob, ['perimetre' => 'private'])->assertSee('Assurance-vie de Bob')->assertDontSee('Maison exemple')->assertDontSee($this->euros('255 000,00'));
        $page = $this->page($this->bob, ['perimetre' => 'common', 'actif' => $house])
            ->assertSeeInOrder(['Maison exemple — valorisations', '31/05/2026', $this->euros('255 000,00'), '01/01/2026', $this->euros('250 000,00'), "Historique de l'actif",
                'actif créé : « Maison exemple », immobilier, suivi à partir du 01/01/2026, commun au foyer, par Alice Martin', 'valorisation ajoutée : '.$this->euros('255 000,00').' au 31/05/2026, par Alice Martin'], false);

        // He values it, and corrects its name: both in his name.
        $page->set(['valuation.on' => '2026-06-10', 'valuation.value' => '256 000'])->call('saveValuation', $house)->assertHasNoErrors()
            ->assertSee('valorisation ajoutée : '.$this->euros('256 000,00').' au 10/06/2026, par Bob Martin')
            ->call('startEditing', $house)->assertSeeInOrder(['value="Commun au foyer" disabled'], false)->set('form.name', 'Maison de famille exemple')->call('save')->assertHasNoErrors()
            ->assertSee('actif modifié : nom : « Maison exemple » devient « Maison de famille exemple », par Bob Martin');
        $added = AssetValuation::query()->where('asset_id', $house)->where('valued_on', '2026-06-10')->sole();
        $this->assertSame([$this->bob->id, 25600000, null, $this->household->id], [$added->created_by, $added->value_cents, $this->maison->refresh()->user_id, $this->maison->household_id]);
        // Both read 431,79 + 256 000,00 in common, less the 7 546,60 of the joint loan.
        $this->assertSame([[25643179, 754660, 24888519, true], [25643179, 754660, 24888519, true]], [$this->sums($this->wealth($this->alice, 'common')), $this->sums($this->wealth($this->bob, 'common'))]);

        // Alice corrects what Bob entered — 257 000,00 —, he archives the asset, she brings it back: each in their name.
        $this->page($this->alice, ['actif' => $house])->call('startValuing', $added->id)->set('valuation.value', '257 000')->call('saveValuation', $house)->assertHasNoErrors()
            ->assertSee('valorisation corrigée : '.$this->euros('256 000,00').' au 10/06/2026 devient '.$this->euros('257 000,00').' au 10/06/2026, par Alice Martin');
        $this->page($this->bob, ['actif' => $house])->call('archive', $house)->assertHasNoErrors()->assertSee('actif archivé à partir du 15/06/2026, par Bob Martin');
        $this->assertSame([[43179, 754660, -711481, true], [43179, 754660, -711481, true]], [$this->sums($this->wealth($this->alice, 'common')), $this->sums($this->wealth($this->bob, 'common'))]);
        $this->page($this->alice, ['actif' => $house])->call('reactivate', $house)->assertHasNoErrors()->assertSee('actif réactivé : il était archivé à partir du 15/06/2026, par Alice Martin');
        $this->assertSame(['Alice Martin', 'Alice Martin', 'Alice Martin', 'Bob Martin', 'Bob Martin', 'Alice Martin', 'Bob Martin', 'Alice Martin'], array_map(fn (string $entry) => Str::afterLast($entry, ' — '), $this->history($this->maison)));
        $common = [25743179, 754660, 24988519, true];
        $this->assertSame([$common, $common, $this->bob->id], [$this->sums($this->wealth($this->alice, 'common')), $this->sums($this->wealth($this->bob, 'common')), $added->refresh()->created_by]);

        // Nobody outside the household reads it or decides about it.
        foreach ([$this->carol, $this->admin] as $outsider) {
            $this->actingAs($outsider);
            $this->assertSame([null, 0], [Asset::query()->find($house), AssetValuation::query()->where('asset_id', $house)->count()]);
            $this->page($outsider, ['actif' => $house])->assertDontSee('Maison')->assertDontSee($this->euros('257 000,00'))->assertDontSee($house);
            foreach ([['startEditing', [$house]], ['saveValuation', [$house]], ['startValuing', [$added->id]], ['removeValuation', [$added->id]], ['archive', [$house]], ['reactivate', [$house]]] as [$action, $arguments]) {
                $this->page($outsider)->set(['valuation.on' => '2026-06-01', 'valuation.value' => '1'])->call($action, ...$arguments)->assertNotFound();
            }
            $this->actingAs($outsider);
            $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->maison->archive(CarbonImmutable::today())));
            $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->maison->addValuation(CarbonImmutable::parse('2026-06-12'), 1)));
        }
        $stored = $this->stored();

        // Bob leaves the household: he loses the house at once — it stays with the household, with everything he decided —
        // and keeps what is private to him: 1 234,56 + 7 777,77.
        $this->move($this->bob, null);
        $this->actingAs($this->bob);
        $this->assertSame([null, 0, ['Assurance-vie de Bob'], ['private' => 'Privé']], [Asset::query()->find($house), AssetValuation::query()->where('asset_id', $house)->count(), Asset::query()->pluck('name')->all(), NetWorth::scopes()]);
        foreach (['accessible', 'private', 'common'] as $scope) {
            $this->assertSame([901233, 0, 901233, true], $this->sums($this->wealth($this->bob, $scope)));
            $this->page($this->bob, ['perimetre' => $scope, 'actif' => $house])->assertSeeInOrder(['Périmètre privé', 'Patrimoine net', $this->euros('9 012,33'), 'Assurance-vie de Bob'])
                ->assertDontSee('Maison')->assertDontSee('Commun au foyer')->assertDontSee($this->euros('257 000,00'))->assertDontSee('wealth-scope')->assertDontSee($house);
        }
        $this->home($this->bob)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('9 012,33')]);
        foreach ([['startEditing', [$house]], ['saveValuation', [$house]], ['startValuing', [$added->id]], ['removeValuation', [$added->id]], ['archive', [$house]], ['reactivate', [$house]]] as [$action, $arguments]) {
            $this->page($this->bob)->set(['valuation.on' => '2026-06-01', 'valuation.value' => '1'])->call($action, ...$arguments)->assertNotFound();
        }
        $this->actingAs($this->bob);
        $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->maison->addValuation(CarbonImmutable::parse('2026-06-12'), 1)));
        // He can no longer enter anything common, and what he enters is his alone.
        $this->assertSame('Un actif commun appartient à un foyer : vous n’appartenez à aucun foyer.', $this->refusal(fn () => Asset::open('Pris', AssetType::Other, CarbonImmutable::today(), true)));
        $this->assertSame($stored, $this->stored());
        $kept = DB::table('assets')->where('id', $house)->first();
        $this->assertSame([null, $this->household->id, 'Maison de famille exemple', 3], [$kept->user_id, $kept->household_id, $kept->name, DB::table('asset_valuations')->where('asset_id', $house)->count()]);
        // Alice reads it as before, with what Bob decided, under his name.
        $this->assertSame($common, $this->sums($this->wealth($this->alice, 'common')));
        $this->page($this->alice, ['actif' => $house])->assertSeeInOrder(['Maison de famille exemple — valorisations', '10/06/2026', $this->euros('257 000,00'), 'valorisation ajoutée : '.$this->euros('256 000,00').' au 10/06/2026, par Bob Martin', 'actif archivé à partir du 15/06/2026, par Bob Martin']);

        // Carol joins it: she reads the house whole — its valuations, its history —, among what she sees with her own
        // account (9 999,99), and decides about it in her name. Nothing private to Alice comes with it.
        $this->move($this->carol, $this->household);
        $this->assertSame([[999999 + 25743179, 754660, 999999 + 24988519, true], $common, [999999, 0, 999999, true]], [$this->sums($this->wealth($this->carol)), $this->sums($this->wealth($this->carol, 'common')), $this->sums($this->wealth($this->carol, 'private'))]);
        $this->assertSame([['Maison de famille exemple'], 3], [Asset::query()->pluck('name')->all(), AssetValuation::query()->count()]);
        $joined = $this->page($this->carol, ['actif' => $house])
            ->assertSeeInOrder(['Périmètre accessible', 'Patrimoine net', $this->euros('259 885,18'), 'Maison de famille exemple — valorisations', '10/06/2026', $this->euros('257 000,00'), '31/05/2026', $this->euros('255 000,00'), '01/01/2026', $this->euros('250 000,00'),
                'actif créé : « Maison exemple », immobilier, suivi à partir du 01/01/2026, commun au foyer, par Alice Martin', 'par Bob Martin', 'actif réactivé : il était archivé à partir du 15/06/2026, par Alice Martin'])
            ->set(['valuation.on' => '2026-06-12', 'valuation.value' => '258 000'])->call('saveValuation', $house)->assertHasNoErrors()
            ->assertSee('valorisation ajoutée : '.$this->euros('258 000,00').' au 12/06/2026, par Carol Durand');
        foreach (['PEA exemple', 'Collection secrète', 'Courant Alice', 'Livret Alice', 'Prêt auto', 'Assurance-vie de Bob', 'Courant Bob'] as $private) {
            $joined->assertDontSee($private);
        }
        $this->assertSame($this->carol->id, AssetValuation::query()->where('asset_id', $house)->where('valued_on', '2026-06-12')->sole()->created_by);
        // 431,79 + 258 000,00 in common, less 7 546,60: the same for Alice and for Carol; Bob still reads none of it.
        $this->assertSame([[25843179, 754660, 25088519, true], [25843179, 754660, 25088519, true], [901233, 0, 901233, true]],
            [$this->sums($this->wealth($this->alice, 'common')), $this->sums($this->wealth($this->carol, 'common')), $this->sums($this->wealth($this->bob))]);
    }
}
