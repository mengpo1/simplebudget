<?php

namespace Tests\Feature\Households;

use App\Livewire\Dashboard;
use App\Livewire\HouseholdPage;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * AD-024 (D): the screens of the split of the common expenses — the page of the household, the
 * register and the home page — as a member reads and uses them.
 *
 * Foyer Martin, read on 15 June 2026. On the joint account: 10 January, − 100,00 (before any key);
 * 10 March, − 12,34; 10 May, − 60,00. Alice spent 345,50 from her own account, Bob 77,77.
 * With the key 50 / 30 / 20 from 1 February, and the line of May given to Bob by hand:
 * - March: 6,17 / 3,70 / 2,47; May: 0 / 60,00 / 0; January is unsplit;
 * - common expenses of 2026: 172,34, of which 100,00 unsplit, 6,17 for Alice, 63,70 for Bob and
 *   2,47 for Chloé; Alice in all: 345,50 + 6,17 = 351,67; Bob: 77,77 + 63,70 = 141,47.
 */
class SplitPagesTest extends SplitCase
{
    /** @var array<string, Transaction> */
    private array $lines = [];

    private function write(bool $withKey = true): void
    {
        if ($withKey) {
            $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        }
        $this->lines = [
            'january' => $this->spent('2026-01-10', -10000, 'Opa'),
            'march' => $this->spent('2026-03-10', -1234, 'Opb'),
            'may' => $this->spent('2026-05-10', -6000, 'Opc'),
            'alice' => $this->spent('2026-03-05', -34550, 'Opd', $this->aliceCourant),
            'bob' => $this->spent('2026-03-06', -7777, 'Ope', $this->bobCourant, $this->bob),
        ];
        if ($withKey) {
            $this->signIn($this->bob);
            TransactionSplit::correct($this->lines['may'], $this->shares(0, 10000, 0));
        }
    }

    /**
     * A page as a person reads it. What the address asks for is always said: a component under test
     * keeps the address of the one tested before it.
     *
     * @param  class-string  $page
     * @param  array<string, string>  $query
     */
    private function page(string $page, User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user->refresh())->withQueryParams($query)->test($page);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function foyer(User $user, array $query = ['periode' => 'this-year']): Testable
    {
        return $this->page(HouseholdPage::class, $user, $query);
    }

    /** The field of a member in the forms of a split. */
    private function field(User $member): string
    {
        return 'm'.$member->id;
    }

    public function test_the_page_of_the_household_shows_its_members_its_key_and_what_the_reader_spent(): void
    {
        $this->write();
        $unsplit = e(route('transactions', ['repartition' => 'none', 'du' => '2026-01-01', 'au' => '2026-12-31']));
        $byHand = e(route('transactions', ['repartition' => 'corrected', 'du' => '2026-01-01', 'au' => '2026-12-31']));

        $this->actingAs($this->alice)->get('/foyer?periode=this-year')->assertOk()
            ->assertSee('<a href="'.route('household').'" aria-current="page"', false)
            ->assertSeeInOrder(['Patrimoine</a>', 'Gestion des comptes</a>', 'Catégories</a>', 'Foyer</a>'], false)
            ->assertSeeInOrder(['<h1>Foyer</h1>', 'ni un virement ni une dette', '<h2>Foyer Martin</h2>', 'Membres : Alice Martin, Bob Martin, Chloé Martin.'], false)
            ->assertSeeInOrder(['Depuis le 01/02/2026', 'Alice Martin '.$this->percent('50,00').', Bob Martin '.$this->percent('30,00').', Chloé Martin '.$this->percent('20,00'), 'Décidée par Alice Martin le 15/06/2026'])
            ->assertSeeInOrder([
                'Mes dépenses privées', $this->euros('345,50'), 'Dépenses communes entières', $this->euros('172,34'),
                'Ma quote-part des dépenses communes', $this->euros('6,17'),
                'Total individuel des dépenses réparties', $this->euros('351,67'), 'Mes dépenses privées + ma quote-part des dépenses communes : '.$this->euros('345,50').' + '.$this->euros('6,17'),
                'Dépenses communes non réparties', $this->euros('100,00'), '1 opération(s) non répartie(s)',
            ])
            ->assertSee('<a href="'.$unsplit.'">1 opération(s) non répartie(s)</a>', false)
            ->assertSeeInOrder(['Part de chaque membre', 'Alice Martin', $this->euros('6,17'), 'Bob Martin', $this->euros('63,70'), 'Chloé Martin', $this->euros('2,47'), 'Non réparties', $this->euros('100,00'), 'Dépenses communes entières', $this->euros('172,34')])
            ->assertSeeInOrder(['Opérations dont la répartition est corrigée', '10/05/2026', 'Opc', 'Compte commun', '-'.$this->euros('60,00'), 'Alice Martin '.$this->percent('0,00').', Bob Martin '.$this->percent('100,00').', Chloé Martin '.$this->percent('0,00'), 'Bob Martin le 15/06/2026'])
            ->assertSee('<a href="'.$byHand.'">', false)
            ->assertSeeInOrder(['Historique des clés', '01/02/2026', 'Alice Martin '.$this->percent('50,00'), 'Alice Martin', '15/06/2026', 'En vigueur'])
            // The total is none of the three indicators, and says so; nothing says who owes what to whom.
            ->assertSee('Ce n\'est ni le solde des flux, ni les liquidités disponibles, ni le reste à vivre.', false)
            ->assertDontSee('doit à')->assertDontSee('Ope')->assertDontSee($this->euros('77,77')); // harness:absent-on-purpose a share of the common expenses is never worded as a debt between members

        // Bob reads the same common figures, and his own private expenses and total: 77,77 and 141,47.
        $this->foyer($this->bob)
            ->assertSeeInOrder(['Mes dépenses privées', $this->euros('77,77'), 'Dépenses communes entières', $this->euros('172,34'), 'Ma quote-part des dépenses communes', $this->euros('63,70'), 'Total individuel des dépenses réparties', $this->euros('141,47')])
            ->assertSeeInOrder(['Part de chaque membre', 'Alice Martin', $this->euros('6,17'), 'Bob Martin', $this->euros('63,70'), 'Chloé Martin', $this->euros('2,47')])
            ->assertDontSee($this->euros('345,50'))->assertDontSee($this->euros('351,67'))->assertDontSee('Opd');

        // Another period: March — 12,34 of common expenses, all of them split.
        $this->foyer($this->chloe, ['periode' => 'custom', 'du' => '2026-03-01', 'au' => '2026-03-31'])
            ->assertSeeInOrder(['Mes dépenses privées', $this->euros('0,00'), 'Dépenses communes entières', $this->euros('12,34'), 'Ma quote-part des dépenses communes', $this->euros('2,47'), 'Total individuel des dépenses réparties', $this->euros('2,47')])
            ->assertSee('Toutes les dépenses communes de la période sont réparties.')
            ->assertSee('Aucune dépense commune de la période n\'a de répartition corrigée à la main.', false)
            ->assertDontSee('Opc');
        // A custom period still to be said shows no figure.
        $this->foyer($this->chloe, ['periode' => 'custom'])->assertSee('Choisissez le premier et le dernier jour de la période.')->assertDontSee('Mes dépenses privées');
    }

    /**
     * The members of the splits given by hand are named beside each line: read together, whatever
     * the number of lines — the page asks the database as much for five of them as for one.
     *
     * Four more lines of May, split by hand: − 10,00 all to Alice, − 20,00 all to Bob, − 30,00 all
     * to Chloé, − 40,00 for a quarter, a quarter and a half.
     */
    public function test_the_page_of_the_household_reads_the_members_of_every_split_by_hand_together(): void
    {
        $this->write();
        $asked = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->foyer($this->alice)->assertSee('Opérations dont la répartition est corrigée');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $forOne = $asked();

        foreach ([1 => $this->shares(10000, 0, 0), 2 => $this->shares(0, 10000, 0), 3 => $this->shares(0, 0, 10000), 4 => $this->shares(2500, 2500, 5000)] as $n => $shares) {
            $line = $this->spent('2026-05-1'.$n, -1000 * $n, 'Opf'.$n);
            $this->signIn($this->bob);
            TransactionSplit::correct($line, $shares);
        }

        $this->assertSame($forOne, $asked());
        $named = fn (string $alice, string $bob, string $chloe): string => 'Alice Martin '.$this->percent($alice).', Bob Martin '.$this->percent($bob).', Chloé Martin '.$this->percent($chloe);
        $this->foyer($this->alice)->assertSeeInOrder([
            'Opérations dont la répartition est corrigée',
            '10/05/2026', 'Opc', $named('0,00', '100,00', '0,00'),
            '11/05/2026', 'Opf1', $named('100,00', '0,00', '0,00'),
            '12/05/2026', 'Opf2', $named('0,00', '100,00', '0,00'),
            '13/05/2026', 'Opf3', $named('0,00', '0,00', '100,00'),
            '14/05/2026', 'Opf4', $named('25,00', '25,00', '50,00'),
            'Historique des clés',
        ]);
    }

    public function test_a_person_without_household_is_told_so_and_nothing_else(): void
    {
        $this->write();

        // The administrator belongs to no household; Bob leaves his, and keeps his private accounts.
        $this->move($this->bob, null);
        foreach ([$this->admin, $this->bob] as $alone) {
            $this->actingAs($alone->refresh())->get('/foyer')->assertOk()
                ->assertSee('Vous n\'appartenez à aucun foyer', false)
                ->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin')->assertDontSee('Clé en vigueur')->assertDontSee('Définir une clé')
                ->assertDontSee('Historique des clés')->assertDontSee('Dépenses communes')->assertDontSee($this->percent('50,00'));
            // Nothing is defined, proposed or confirmed without a household: "not found".
            $this->foyer($alone)->call('startDefining')->assertNotFound();
            $this->foyer($alone)->set(['defining' => true, 'key.starts_on' => '2026-02-01', 'key.shares' => [$this->field($this->alice) => '100']])->call('propose')->assertNotFound();
            $this->foyer($alone)->set(['defining' => true, 'proposed' => true, 'key.starts_on' => '2026-02-01'])->call('confirm', 'anything')->assertNotFound();
            // The home page offers them nothing of a household, and the register no filter of it.
            $this->page(Dashboard::class, $alone, ['periode' => 'this-year'])->assertDontSee('quote-part')->assertDontSee('non répartie');
            $register = $this->page(Transactions::class, $alone)->assertDontSee('filter-sharing')->assertDontSee('non répartie');
            $this->assertSame([], $register->viewData('splits'));
            // Nor does the detail of a line — Bob has one left — say or offer anything of a split.
            if ($alone->is($this->bob)) {
                $register->call('toggleDetail', $this->lines['bob']->id)->assertSeeInOrder(['Ope', 'Libellé en entier', 'Origine'])
                    ->assertDontSee('Répartition entre les membres du foyer')->assertDontSee('Répartie :')->assertDontSee('Corriger la répartition');
            }
        }
        $this->assertSame(2, DB::table('split_keys')->count());

        // And nobody reads the page without being signed in.
        auth()->logout();
        $this->get('/foyer')->assertRedirect('/login');
    }

    public function test_a_member_defines_a_key_from_equal_shares_that_are_only_a_proposal(): void
    {
        $this->write(withKey: false);
        [$a, $b, $c] = [$this->field($this->alice), $this->field($this->bob), $this->field($this->chloe)];

        // No key: said so, and every common expense is unsplit — 172,34 in three lines.
        $page = $this->foyer($this->alice)
            ->assertSee('Aucune clé : les dépenses communes ne sont pas réparties.')
            ->assertSee('Aucune clé n\'a encore été définie pour ce foyer.', false)
            ->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('0,00'), 'Dépenses communes non réparties', $this->euros('172,34'), '3 opération(s) non répartie(s)']);

        // The form starts from equal shares — 33,34 / 33,33 / 33,33, a whole — from today: nothing is written by that.
        $page->call('startDefining')
            ->assertSet('key', ['starts_on' => '2026-06-15', 'shares' => [$a => '33,34', $b => '33,33', $c => '33,33']])
            ->assertSee('Total : '.$this->percent('100,00').'.')
            ->assertSee('Part de Alice Martin (%)')->assertSee('Part de Bob Martin (%)')->assertSee('Part de Chloé Martin (%)');
        $this->assertSame(0, DB::table('split_keys')->count());

        // What is typed is added up as it is typed; shares that are no whole are refused, and nothing is written.
        $page->set("key.shares.{$a}", '50')->assertSee('Total : '.$this->percent('116,66'))->assertSee('les parts doivent totaliser exactement 100')
            ->call('propose')->assertHasErrors(['key'])->assertSee('Les parts doivent totaliser exactement 100')
            ->set("key.shares.{$b}", 'trente')->assertSee('Total : indiquez pour chaque membre un pourcentage')
            ->call('propose')->assertHasErrors(['key.shares'])
            ->set("key.shares.{$b}", '33,333')->call('propose')->assertHasErrors(['key.shares'])
            ->set("key.shares.{$b}", '-30')->call('propose')->assertHasErrors(['key.shares'])
            ->set("key.shares.{$b}", '130')->set("key.shares.{$c}", '0')->call('propose')->assertHasErrors(['key'])->assertSee('Chaque part va de 0 à 100')
            // A day to come, or what is no day.
            ->set(['key.shares' => [$a => '50', $b => '30', $c => '20'], 'key.starts_on' => '2026-06-16'])->call('propose')->assertHasErrors(['key.starts_on'])->assertSee('aujourd’hui au plus tard')
            ->set('key.starts_on', 'demain')->call('propose')->assertHasErrors(['key.starts_on'])
            ->set('key.starts_on', '2026-02-30')->call('propose')->assertHasErrors(['key.starts_on']);
        $this->assertSame(0, DB::table('split_keys')->count());

        // From 16 June nothing could be decided; from today, no line is there to take the key: it is written at once.
        $page->set('key.starts_on', '2026-06-15')->set(['key.shares' => [$a => '50', $b => '30,0', $c => ' 20.00 % ']])
            ->call('propose')->assertHasNoErrors()->assertSet('defining', false)
            ->assertSee('Clé de répartition enregistrée à partir du 15/06/2026 : Alice Martin '.$this->percent('50,00').', Bob Martin '.$this->percent('30,00').', Chloé Martin '.$this->percent('20,00'))
            ->assertSeeInOrder(['Depuis le 15/06/2026', 'Décidée par Alice Martin le 15/06/2026', 'Historique des clés', '15/06/2026', 'En vigueur']);
        $this->assertSame([['2026-06-15', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)]], $this->keys($this->martin->id));

        // What a browser adds to the form names nobody: a share for a person of another household is never read.
        $this->foyer($this->bob)->call('startDefining')
            ->set(['key.starts_on' => '2026-06-15', 'key.shares' => [$a => '0', $b => '50', $c => '50', $this->field($this->carol) => '50', 'm999999' => '10']])
            ->call('propose')->assertHasNoErrors();
        $this->assertSame($this->shares(0, 5000, 5000), $this->keys($this->martin->id)[1][5]);
        $this->assertSame(6, DB::table('split_key_shares')->count());
    }

    public function test_a_key_that_changes_past_splits_shows_what_it_changes_and_waits_to_be_confirmed(): void
    {
        $this->write();
        [$a, $b, $c] = [$this->field($this->alice), $this->field($this->bob), $this->field($this->chloe)];
        $stored = $this->stored();

        // From 1 March at 20 / 30 / 50: the line of March alone takes it — May is split by hand —, 12,34: before,
        // 6,17 / 3,70 / 2,47; after, 246,8, 370,2 and 617: 2,47 / 3,70 / 6,17.
        $page = $this->foyer($this->chloe)->call('startDefining')
            ->set(['key.starts_on' => '2026-03-01', 'key.shares' => [$a => '20', $b => '30', $c => '50']])
            ->call('propose')->assertHasNoErrors()->assertSet('proposed', true)->assertSet('defining', true)
            ->assertSeeInOrder([
                'Cette clé modifie la répartition d', 'rien n', 'encore enregistré', '1 dépense(s) commune(s)', 'à partir du 01/03/2026', 'pour '.$this->euros('12,34').' au total',
                'Part actuelle', 'Part avec cette clé',
                'Alice Martin', $this->euros('6,17'), $this->euros('2,47'), '-'.$this->euros('3,70'),
                'Bob Martin', $this->euros('3,70'), $this->euros('3,70'), $this->euros('0,00'),
                'Chloé Martin', $this->euros('2,47'), $this->euros('6,17'), '+'.$this->euros('3,70'),
                'Confirmer et enregistrer la clé',
            ], false);
        // Showing it wrote nothing.
        $this->assertSame($stored, $this->stored());
        $told = $page->viewData('told');
        $this->assertSame([1, -1234], [$told['lines'], $told['cents']]);

        // Confirming anything else than what is shown writes nothing.
        $page->call('confirm', 'not-what-was-shown')->assertHasErrors(['key'])->assertSee('ses conséquences ne sont pas celles qui ont été confirmées')->assertSet('proposed', true);
        $this->assertSame($stored, $this->stored());

        // The form changes once the consequences were read: there is nothing to confirm any more.
        $changed = $this->foyer($this->chloe)->call('startDefining')
            ->set(['key.starts_on' => '2026-03-01', 'key.shares' => [$a => '20', $b => '30', $c => '50']])->call('propose')
            ->set("key.shares.{$a}", '25')->assertSet('proposed', false)->assertDontSee('Confirmer et enregistrer la clé');
        $changed->call('confirm', $told['token'])->assertNotFound();
        $this->assertSame($stored, $this->stored());

        // The register changes after the consequences were read — 3,00 more on 1 April: what was shown is no longer
        // what would be written. Nothing is, and the page shows what the key would change now: two lines, 15,34.
        $this->spent('2026-04-01', -300, 'Opf');
        $this->signIn($this->chloe);
        $page->call('confirm', $told['token'])->assertHasErrors(['key'])->assertSee('Relisez les conséquences, puis confirmez.')
            ->assertSeeInOrder(['2 dépense(s) commune(s)', 'pour '.$this->euros('15,34').' au total', 'Confirmer et enregistrer la clé']);
        $this->assertSame($stored, $this->stored());
        $again = $page->viewData('told');
        $this->assertNotSame($told['token'], $again['token']);

        // Confirmed as it is now shown, the key is written, by the member who confirmed it.
        $page->call('confirm', $again['token'])->assertHasNoErrors()->assertSet('defining', false)->assertSet('proposed', false)
            ->assertSee('Clé de répartition enregistrée à partir du 01/03/2026')
            ->assertSeeInOrder(['Historique des clés', '01/03/2026', 'Alice Martin '.$this->percent('20,00'), 'Chloé Martin', 'En vigueur', '01/02/2026', 'Alice Martin '.$this->percent('50,00'), 'Appliquée jusqu\'au 28/02/2026'], false);
        $this->assertSame($this->abc(-247, -370, -617), $this->parts($this->alice, $this->lines['march']));
        $this->assertSame($this->abc(0, -6000, 0), $this->parts($this->alice, $this->lines['may']));
        $this->assertSame(['2026-03-01', 'defined', $this->chloe->id, false, null, $this->shares(2000, 3000, 5000)], $this->keys($this->martin->id)[1]);

        // Cancelling leaves nothing: neither a key nor the form.
        $this->foyer($this->alice)->call('startDefining')->set(['key.starts_on' => '2026-01-01', 'key.shares' => [$a => '100', $b => '0', $c => '0']])
            ->call('propose')->assertSee('dont 1 non répartie(s) aujourd', false)->call('cancel')->assertSet('defining', false)->assertSet('proposed', false)->assertDontSee('Confirmer et enregistrer la clé');
        $this->assertSame(2, DB::table('split_keys')->count());
    }

    public function test_the_history_keeps_replaced_keys_closed_keys_and_the_members_of_the_time(): void
    {
        $this->write();
        $this->travelTo($this->day('2026-06-15 15:00'));
        $this->key($this->bob, '2026-02-01', $this->shares(4000, 4000, 2000));
        $this->move($this->bob, null);

        $this->foyer($this->alice)
            ->assertSee('Membres : Alice Martin, Chloé Martin.')
            ->assertSeeInOrder(['Aucune clé : les dépenses communes ne sont pas réparties.', 'La clé précédente est close depuis le 15/06/2026 (départ d’un membre)'])
            // Latest first: the entry that closed the key; then, for 1 February, the key that stands before the one it replaced.
            ->assertSeeInOrder([
                'Historique des clés',
                '15/06/2026', 'Clé close — départ d’un membre', 'Aucune clé en vigueur depuis ce jour',
                '01/02/2026', 'Alice Martin '.$this->percent('40,00').', Bob Martin '.$this->percent('40,00').', Chloé Martin '.$this->percent('20,00'), 'Bob Martin', '15/06/2026', 'Appliquée jusqu', '14/06/2026',
                '01/02/2026', 'Alice Martin '.$this->percent('50,00').', Bob Martin '.$this->percent('30,00').', Chloé Martin '.$this->percent('20,00'), 'Alice Martin', '15/06/2026', 'Remplacée le 15/06/2026 par Bob Martin',
            ], false)
            // 12,34 at 40 / 40 / 20: 493,6, 493,6 and 246,8; two cents left — one to the remainder of 0,8, the other to
            // the first of the two of 0,6: 4,94 / 4,93 / 2,47. May stays to Bob by hand: 4,93 + 60,00.
            ->assertSeeInOrder(['Part de chaque membre', 'Alice Martin', $this->euros('4,94'), 'Chloé Martin', $this->euros('2,47'), 'Bob Martin', '(ancien membre)', $this->euros('64,93'), 'Non réparties', $this->euros('100,00')], false);

        // The form of a new key lists the members of the moment only.
        $this->foyer($this->alice)->call('startDefining')
            ->assertSet('key.shares', [$this->field($this->alice) => '50,00', $this->field($this->chloe) => '50,00'])
            ->assertSee('Part de Chloé Martin (%)')->assertDontSee('Part de Bob Martin (%)');

        // A key for the past shares out what who left had: said before it is confirmed.
        $this->foyer($this->alice)->call('startDefining')
            ->set(['key.starts_on' => '2026-03-01', 'key.shares' => [$this->field($this->alice) => '50', $this->field($this->chloe) => '50']])->call('propose')
            ->assertSeeInOrder(['1 dépense(s) commune(s)', 'du 01/03/2026 au 14/06/2026', 'Bob Martin', '(ancien membre)', $this->euros('4,93'), $this->euros('0,00'), 'la part qu', 'avaient les anciens membres serait répartie entre les membres actuels'], false);
    }

    public function test_the_register_shows_the_split_of_a_common_expense_and_lets_a_member_correct_it(): void
    {
        $this->write();
        $register = $this->register();
        [$a, $b, $c] = [$this->field($this->alice), $this->field($this->bob), $this->field($this->chloe)];
        $all = ['du' => '2026-01-01', 'tri' => 'date', 'sens' => 'asc'];

        // On its row, the common expense that no key covers says so, and it alone; how each is split is in its detail.
        $page = $this->page(Transactions::class, $this->alice, $all)
            ->assertSeeInOrder(['Opa', '<span class="badge warning">non répartie</span>', 'Opd', 'Opb', 'Opc'], false);
        $this->assertSame(1, substr_count($page->html(), 'non répartie</span>'));
        $page->assertDontSee('Répartition entre les membres du foyer')->assertDontSee('Corriger la répartition')->assertDontSee('Revenir à la clé');
        // Only the three common expenses carry a split and its action: nothing on a line of a private account.
        [$split, $common] = [array_keys($page->viewData('splits')), [$this->lines['january']->id, $this->lines['march']->id, $this->lines['may']->id]];
        sort($split);
        sort($common);
        $this->assertSame($common, $split);
        $page->call('toggleDetail', $this->lines['january']->id)
            ->assertSeeInOrder(['Opa', 'Répartition entre les membres du foyer', 'Non répartie : aucune clé de répartition ne couvre sa date.', 'Corriger la répartition'])
            ->assertDontSee('Revenir à la clé')
            ->call('toggleDetail', $this->lines['march']->id)
            ->assertSeeInOrder(['Opb', 'Répartition entre les membres du foyer', 'Répartie : Alice Martin -'.$this->euros('6,17').', Bob Martin -'.$this->euros('3,70').', Chloé Martin -'.$this->euros('2,47'), '(clé du 01/02/2026)', 'Corriger la répartition'])
            ->assertDontSee('Revenir à la clé')
            ->call('toggleDetail', $this->lines['may']->id)
            ->assertSeeInOrder(['Opc', 'Répartition entre les membres du foyer', 'Répartie : Alice Martin '.$this->euros('0,00').', Bob Martin -'.$this->euros('60,00').', Chloé Martin '.$this->euros('0,00'), '(corrigée par Bob Martin le 15/06/2026)', 'Corriger la répartition', 'Revenir à la clé'])
            ->call('toggleDetail', $this->lines['alice']->id)
            ->assertSeeInOrder(['Opd', 'Libellé en entier', 'Origine'])
            ->assertDontSee('Répartition entre les membres du foyer')->assertDontSee('Corriger la répartition')->assertDontSee('Revenir à la clé');
        // One detail at a time: each of the three says its split once, and the corrected one alone offers to take it back.
        foreach (['january' => 0, 'march' => 0, 'may' => 1] as $line => $reverts) {
            $page->call('toggleDetail', $this->lines[$line]->id);
            $this->assertSame(1, substr_count($page->html(), 'wire:click="startSplitting('));
            $this->assertSame($reverts, substr_count($page->html(), 'wire:click="revertSplit('));
        }

        // The form starts from the split the line has: the key of its day, here.
        $page->call('startSplitting', $this->lines['march']->id)
            ->assertSet('shares', [$a => '50,00', $b => '30,00', $c => '20,00'])
            ->assertSeeInOrder(['Corriger la répartition', '10/03/2026 · Opb · Compte commun · -'.$this->euros('12,34'), 'Part de Alice Martin (%)', 'Total : '.$this->percent('100,00').'.'])
            // 12,34 at 25 / 25 / 50: 308,5, 308,5 and 617 — 3,09 / 3,08 / 6,17.
            ->set('shares', [$a => '25', $b => '25', $c => '49'])->assertSee('Total : '.$this->percent('99,00'))
            ->call('saveSplit')->assertHasErrors(['split'])->assertSee('Les parts doivent totaliser exactement 100')
            ->set("shares.{$c}", 'x')->call('saveSplit')->assertHasErrors(['split'])
            ->set("shares.{$c}", '50')->call('saveSplit')->assertHasNoErrors()->assertSet('splittingId', null)
            ->assertSee('Répartition corrigée pour cette opération : Alice Martin '.$this->percent('25,00').', Bob Martin '.$this->percent('25,00').', Chloé Martin '.$this->percent('50,00'))
            // The detail of the line, left open under it, says the new split.
            ->assertSet('detailId', $this->lines['march']->id)
            ->assertSeeInOrder(['Opb', 'Répartie : Alice Martin -'.$this->euros('3,09').', Bob Martin -'.$this->euros('3,08').', Chloé Martin -'.$this->euros('6,17'), '(corrigée par Alice Martin le 15/06/2026)']);
        $this->assertSame($this->abc(-309, -308, -617), $this->parts($this->bob, $this->lines['march']));

        // A line that no key covers takes a split by hand as well: the form then starts from equal shares.
        $this->page(Transactions::class, $this->chloe, $all)->call('startSplitting', $this->lines['january']->id)
            ->assertSet('shares', [$a => '33,34', $b => '33,33', $c => '33,33'])
            ->set('shares', [$a => '100', $b => '0', $c => '0'])->call('saveSplit')->assertHasNoErrors()
            ->assertSeeInOrder(['Opa', 'Répartie : Alice Martin -'.$this->euros('100,00'), '(corrigée par Chloé Martin le 15/06/2026)'])
            ->assertDontSee('non répartie</span>', false);

        // Its history is shown with the form; taken back, the line follows its key again — or is unsplit again.
        $this->travelTo($this->day('2026-06-16 10:00'));
        $this->page(Transactions::class, $this->bob, $all)->call('startSplitting', $this->lines['may']->id)
            ->assertSet('shares', [$a => '0,00', $b => '100,00', $c => '0,00'])
            ->assertSeeInOrder(['Répartitions corrigées de cette opération', 'Le 15/06/2026 par Bob Martin', 'Bob Martin '.$this->percent('100,00'), 'en vigueur'])
            ->call('revertSplit', $this->lines['may']->id)->assertHasNoErrors()
            ->assertSee('L’opération suit de nouveau la clé de sa date')
            // 60,00 at 50 / 30 / 20: 30,00 / 18,00 / 12,00.
            ->assertSeeInOrder(['Opc', 'Répartie : Alice Martin -'.$this->euros('30,00').', Bob Martin -'.$this->euros('18,00').', Chloé Martin -'.$this->euros('12,00'), '(clé du 01/02/2026)'])
            ->call('startSplitting', $this->lines['may']->id)
            ->assertSeeInOrder(['Répartitions corrigées de cette opération', 'Le 15/06/2026 par Bob Martin', 'retirée ou remplacée le 16/06/2026 par Bob Martin'])
            ->call('revertSplit', $this->lines['may']->id)->assertHasErrors(['register'])->assertSee('n’est pas corrigée')
            ->call('revertSplit', $this->lines['january']->id)->assertHasNoErrors()->assertSeeInOrder(['Opa', '<span class="badge warning">non répartie</span>'], false);

        // None of it wrote a line or a version.
        $this->assertSame($register, $this->register());
        $this->assertSame([[$this->alice->id, null], [$this->bob->id, $this->bob->id], [$this->chloe->id, $this->bob->id]], DB::table('transaction_splits')->orderBy('created_at')->orderBy('created_by')->get()->map(fn (object $split) => [$split->created_by, $split->removed_by])->all());
    }

    public function test_the_register_lists_the_common_expenses_that_are_unsplit_or_split_by_hand(): void
    {
        $this->write();
        $this->spent('2026-01-12', 5000, 'Opg');
        $this->spent('2026-01-13', -900, 'Oph', $this->aliceCourant);
        $listed = fn (Testable $page): array => collect($page->viewData('lines')->items())->pluck('label')->sort()->values()->all();

        foreach ([$this->alice, $this->bob, $this->chloe] as $reader) {
            $this->assertSame(['Opa'], $listed($this->page(Transactions::class, $reader, ['repartition' => 'none'])->assertSee('filter-sharing')->assertSee('aucune clé de répartition ne couvre')));
            $this->assertSame(['Opc'], $listed($this->page(Transactions::class, $reader, ['repartition' => 'corrected'])->assertSee('corrigée à la main')));
        }
        // With the days of a period, as the pages link to it; and with another filter.
        $this->assertSame([], $listed($this->page(Transactions::class, $this->alice, ['repartition' => 'none', 'du' => '2026-02-01', 'au' => '2026-12-31'])));
        $this->assertSame(['Opa'], $listed($this->page(Transactions::class, $this->alice, ['repartition' => 'none', 'du' => '2026-01-01', 'au' => '2026-01-31', 'type' => 'expense'])));
        $this->assertSame([], $listed($this->page(Transactions::class, $this->alice, ['repartition' => 'none', 'type' => 'income'])));
        $this->assertSame([], $listed($this->page(Transactions::class, $this->alice, ['repartition' => 'none', 'type' => 'deleted'])));
        // What is no value of the filter lists nothing, rather than everything.
        $this->assertSame([], $listed($this->page(Transactions::class, $this->alice, ['repartition' => 'all'])));

        // A person of another household lists their own; a person without household lists nothing.
        $theirs = $this->line($this->carol, $this->durandJoint, '2026-03-03', -4000, 'Opi');
        $this->assertSame(['Opi'], $listed($this->page(Transactions::class, $this->carol, ['repartition' => 'none'])));
        $this->assertSame([], $listed($this->page(Transactions::class, $this->carol, ['repartition' => 'corrected'])));
        $this->assertSame([], $listed($this->page(Transactions::class, $this->admin, ['repartition' => 'none'])));
        $this->assertSame([], $listed($this->page(Transactions::class, $this->admin, ['repartition' => 'corrected'])));
        $this->assertNotNull($theirs->id);

        // Clearing the filters clears this one.
        $this->page(Transactions::class, $this->alice, ['repartition' => 'none'])->call('clearFilters')->assertSet('sharing', '');
    }

    public function test_the_home_page_gives_a_member_their_part_and_what_is_unsplit(): void
    {
        $this->write();
        $unsplit = e(route('transactions', ['repartition' => 'none', 'du' => '2026-01-01', 'au' => '2026-12-31']));
        $foyer = e(route('household', ['periode' => 'custom', 'du' => '2026-01-01', 'au' => '2026-12-31']));

        $home = $this->page(Dashboard::class, $this->alice, ['periode' => 'this-year'])
            ->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('6,17'), '1 dépense(s) commune(s) non répartie(s)', $this->euros('100,00')])
            ->assertSee('<a href="'.$unsplit.'">1 dépense(s) commune(s) non répartie(s)</a>', false)
            ->assertSee('<a href="'.$foyer.'">Foyer</a>', false);
        // Whatever the accounts ticked: her own account alone leaves the part as it is.
        $this->page(Dashboard::class, $this->alice, ['periode' => 'this-year', 'comptes' => $this->aliceCourant->id])
            ->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('6,17')]);
        // The existing figures are as they were: expenses of the year on what she sees — 100,00 + 12,34 + 60,00 + 345,50.
        $home->assertSeeInOrder(['Dépenses effectuées', $this->euros('517,84')]);
        $this->assertSame(-51784, $home->viewData('totals')['expense']);

        $this->page(Dashboard::class, $this->bob, ['periode' => 'this-year'])->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('63,70'), '1 dépense(s) commune(s) non répartie(s)']);
        // A period where everything is split says nothing of unsplit expenses.
        $this->page(Dashboard::class, $this->chloe, ['periode' => 'custom', 'du' => '2026-03-01', 'au' => '2026-03-31'])
            ->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('2,47')])->assertDontSee('non répartie(s)');
        // A person of a household without key reads a part of nothing and what is unsplit; one without household, nothing.
        $this->line($this->carol, $this->durandJoint, '2026-03-03', -4000, 'Opi');
        $this->page(Dashboard::class, $this->carol, ['periode' => 'this-year'])->assertSeeInOrder(['Ma quote-part des dépenses communes', $this->euros('0,00'), '1 dépense(s) commune(s) non répartie(s)', $this->euros('40,00')]);
        Account::factory()->ownedBy($this->admin)->create(['name' => 'Courant Dana']);
        $this->page(Dashboard::class, $this->admin, ['periode' => 'this-year'])->assertSee('Dépenses effectuées')->assertDontSee('quote-part')->assertDontSee('non répartie');
    }

    public function test_the_actions_of_a_split_answer_not_found_for_what_is_no_common_expense_of_the_reader(): void
    {
        $this->write();
        $stored = $this->stored();
        $theirs = $this->line($this->carol, $this->durandJoint, '2026-03-03', -4000, 'Opi');
        $income = $this->spent('2026-03-12', 250000, 'Opj');
        $removed = $this->spent('2026-03-13', -800, 'Opk');
        $removed->delete();
        $three = [$this->field($this->alice) => '50', $this->field($this->bob) => '30', $this->field($this->chloe) => '20'];

        // For a member: a private line — their own or not —, income, a removed line, a line of another household, no line at all.
        foreach ([$this->lines['alice']->id, $this->lines['bob']->id, $income->id, $removed->id, $theirs->id, '99999999-9999-4999-8999-999999999999', 'x', ''] as $id) {
            $this->page(Transactions::class, $this->alice)->call('startSplitting', $id)->assertNotFound();
            $this->page(Transactions::class, $this->alice)->set(['splittingId' => $id, 'shares' => $three])->call('saveSplit')->assertNotFound();
            $this->page(Transactions::class, $this->alice)->call('revertSplit', $id)->assertNotFound();
        }
        // For anybody else: every line of the household, whatever is sent with it.
        foreach ([$this->carol, $this->admin] as $outsider) {
            foreach ([$this->lines['march']->id, $this->lines['may']->id, $this->lines['january']->id] as $id) {
                $this->page(Transactions::class, $outsider)->call('startSplitting', $id)->assertNotFound();
                $this->page(Transactions::class, $outsider)->set(['splittingId' => $id, 'shares' => $three])->call('saveSplit')->assertNotFound();
                $this->page(Transactions::class, $outsider)->set(['splittingId' => $id, 'shares' => [$this->field($this->carol) => '100']])->call('saveSplit')->assertNotFound();
                $this->page(Transactions::class, $outsider)->call('revertSplit', $id)->assertNotFound();
            }
        }
        $this->assertSame($stored, $this->stored());
        $this->assertSame(1, DB::table('split_keys')->count());
    }
}
