<?php

namespace Tests\Feature\Wealth;

use App\Enums\AssetType;
use App\Livewire\Dashboard;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Loan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The page "Patrimoine" and the tile of the home page as their readers use them (REQ-21, AD-024):
 * what is owned, what is owed and the net wealth of a perimeter on a day, what is missing, the
 * assets that are no bank account — entered, valued, corrected, archived and brought back —, how
 * the wealth changed, its history and the savings accounts. Amounts are worked out by hand from the
 * table of WealthCase and written as a reader sees them, thin spaces included.
 */
class WealthPagesTest extends WealthCase
{
    /** A table in its frame: the frame scrolls, carries the name of the table and is reached from the keyboard. */
    private const FRAME = '/<div class="scroll" role="region" aria-label="[^"]+" tabindex="0">\s*<table style="--c1: [^"]+" class="labelled plain(?: compact)?">/';

    /** What the page says of a date it does not show. */
    private const REFUSED = "Cette date n'est pas un jour passé ou d'aujourd'hui : le patrimoine est montré à aujourd'hui.";

    private const NOT_COMPARABLE = 'Ces deux dates ne sont pas directement comparables.';

    /**
     * The home page as a person reads it. What the address asks for is always said: a component
     * under test keeps the address of the one tested before it.
     *
     * @param  array<string, string>  $query
     */
    private function home(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Dashboard::class);
    }

    /**
     * The table of the evolution as a test expects it, read on 15 June 2026: its heading, then each
     * line with what the test says of its three cells.
     *
     * @param  list<list<string>>  $cells
     * @return list<list<string>>
     */
    private function table(string $first, array $cells): array
    {
        $labels = ['Soldes bancaires (comptes courants et épargne, soldes positifs)', 'Valeur des autres actifs', 'Patrimoine brut', 'dont découverts', 'dont crédits', 'Dettes', 'Patrimoine net'];

        // The first column has a name too, for whoever does not see that it lists what is compared.
        return [['Élément', "Au {$first}", 'Au 15/06/2026', 'Variation'], ...array_map(fn (string $label, array $line) => [$label, ...$line], $labels, $cells)];
    }

    /**
     * What a tile says under its label, as it is read: an amount, said incomplete or not, or the
     * words for what is no figure.
     */
    private function tile(Testable $page, string $label): string
    {
        return trim((string) preg_replace('/[ \t\r\n]+/', ' ', strip_tags(Str::before(Str::after($page->html(), '<p class="label">'.$label.'</p>'), '</p>'))));
    }

    /**
     * The three tiles of the wealth of a day: what is owned, what is owed, the difference.
     *
     * @return list<string>
     */
    private function tiles(Testable $page): array
    {
        return [$this->tile($page, 'Patrimoine brut'), $this->tile($page, 'Dettes'), $this->tile($page, 'Patrimoine net')];
    }

    /**
     * The table of the evolution as it is read, line by line: what is compared, the first day, the
     * second, the change.
     *
     * @return list<list<string>>
     */
    private function compared(Testable $page): array
    {
        $table = Str::before(Str::after($page->html(), '<h2>Évolution</h2>'), '</table>');
        preg_match_all('#<tr[^>]*>(.*?)</tr>#s', $table, $lines);

        return array_map(function (string $line): array {
            preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#s', $line, $cells);

            // The spaces of the page alone are folded: those of an amount are part of what is read.
            return array_map(fn (string $cell) => trim((string) preg_replace('/[ \t\r\n]+/', ' ', strip_tags($cell))), $cells[1]);
        }, $lines[1]);
    }

    public function test_the_page_shows_what_is_owned_what_is_owed_and_the_net_wealth_of_each_perimeter(): void
    {
        [$register, $stored] = [$this->register(), $this->stored()];

        $this->get('/patrimoine')->assertOk()
            ->assertSee('<a href="'.route('wealth').'" aria-current="page"', false)
            ->assertSeeInOrder(['Crédits</a>', 'Patrimoine</a>', 'Gestion des comptes</a>'], false)
            ->assertSeeInOrder(['<h1>Patrimoine</h1>', 'Patrimoine au 15/06/2026', $this->euros('272 906,79'), $this->euros('11 096,60'), $this->euros('261 810,19')], false);

        // Everything Alice sees, the perimeter shown unless another is asked for: 2 131,79 + 5 175,00 + 10 600,00 + 255 000,00
        // owned, 3 550,00 + 7 546,60 owed.
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['Périmètre accessible : ce que vous voyez', "C'est ce que vous voyez, pas ce que vous détenez juridiquement : aucune quote-part de propriété n'est calculée."], false)
            ->assertSeeInOrder(['Patrimoine au 15/06/2026', 'Patrimoine brut', $this->euros('272 906,79'), 'Dettes', $this->euros('11 096,60'), 'Patrimoine net', $this->euros('261 810,19'),
                "Ce n'est ni le solde des flux d'une période, ni les liquidités disponibles."], false)
            // Class by class, each element with where its value comes from — and the day of its valuation.
            ->assertSeeInOrder(['<h2>Ce qui est possédé</h2>', 'Comptes courants', $this->euros('2 131,79'), 'Compte commun', 'solde calculé', $this->euros('431,79'), 'Courant Alice', 'solde calculé', $this->euros('1 700,00'),
                'Épargne', $this->euros('5 175,00'), 'Livret Alice', 'solde calculé', $this->euros('5 175,00'), 'Portefeuilles de titres', $this->euros('10 600,00'), 'PEA exemple', 'valorisation du 30/04/2026', $this->euros('10 600,00'),
                'Immobilier', $this->euros('255 000,00'), 'Maison exemple', 'valorisation du 31/05/2026', $this->euros('255 000,00'), 'Patrimoine brut', $this->euros('272 906,79')], false)
            // The loans, by what is kept as left to repay of each, with where it comes from and a link to their page.
            ->assertSeeInOrder(['<h2>Ce qui est dû</h2>', 'Crédits', $this->euros('11 096,60'), '<a href="'.route('loans', ['detail' => $this->auto->id]).'">Prêt auto</a>', 'actualisé depuis le constat du 30/04/2026', '— estimation', $this->euros('3 550,00'),
                '<a href="'.route('loans', ['detail' => $this->immo->id]).'">Prêt immobilier commun</a>', "d'après les paiements", '— estimation', '2 échéance(s) échue(s) sans paiement qui compte : dette peut-être surestimée', $this->euros('7 546,60'),
                'Dettes', $this->euros('11 096,60'), 'Un crédit est compté pour son capital restant dû retenu', '<a href="'.route('loans').'">Crédits</a>', 'il ne se saisit pas ici'], false)
            ->assertSeeInOrder(['<h2>Actifs hors comptes bancaires</h2>', 'Maison exemple', 'Immobilier', 'Commun au foyer', 'depuis le 01/01/2026', $this->euros('255 000,00'), 'valorisation du 31/05/2026',
                'PEA exemple', 'Portefeuille de titres', 'Privé', 'depuis le 01/01/2026', $this->euros('10 600,00'), 'valorisation du 30/04/2026'], false)
            ->assertDontSee('Découverts')->assertDontSee('Patrimoine incomplet.')->assertDontSee('Assurance-vie de Bob')->assertDontSee('Courant Bob');
        // The three words are never used one for another, and two are never used at all.
        $html = $page->html();
        $this->assertStringContainsString('Patrimoine net', $html);
        foreach (['rendement', 'capacité'] as $never) {
            $this->assertStringNotContainsStringIgnoringCase($never, $html);
        }

        // What is private to her: 1 700,00 + 5 175,00 + 10 600,00 owned, 3 550,00 owed.
        $private = $this->page($this->alice, ['perimetre' => 'private'])
            ->assertSee('Périmètre privé : vos comptes privés, vos actifs privés et les crédits de ces comptes.')
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('17 475,00'), 'Dettes', $this->euros('3 550,00'), 'Patrimoine net', $this->euros('13 925,00')])
            ->assertSeeInOrder(['Comptes courants', $this->euros('1 700,00'), 'Courant Alice', 'Épargne', $this->euros('5 175,00'), 'Portefeuilles de titres', $this->euros('10 600,00'), 'Crédits', $this->euros('3 550,00'), 'Prêt auto']);
        foreach (['Compte commun', 'Maison exemple', 'Prêt immobilier commun', $this->euros('255 000,00'), $this->euros('7 546,60'), 'pas ce que vous détenez juridiquement', "Vous n'appartenez à aucun foyer"] as $absent) {
            $private->assertDontSee($absent, false);
        }

        // What is common to her household: 431,79 + 255 000,00 owned, 7 546,60 owed. Chosen from the page.
        $common = $this->page($this->alice)->set('scope', 'common')
            ->assertSeeInOrder(['Périmètre commun : les comptes joints de votre foyer, ses actifs communs et les crédits de ces comptes.', "Il est le même pour chaque membre du foyer, et rien de ce qui est privé à l'un d'eux n'y entre."], false)
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('255 431,79'), 'Dettes', $this->euros('7 546,60'), 'Patrimoine net', $this->euros('247 885,19')])
            ->assertSeeInOrder(['Comptes courants', $this->euros('431,79'), 'Compte commun', 'Immobilier', $this->euros('255 000,00'), 'Maison exemple', 'Crédits', $this->euros('7 546,60'), 'Prêt immobilier commun']);
        foreach (['Courant Alice', 'Livret Alice', 'PEA exemple', 'Prêt auto', $this->euros('10 600,00'), $this->euros('3 550,00'), 'pas ce que vous détenez juridiquement'] as $absent) {
            $common->assertDontSee($absent, false);
        }
        // A perimeter that is none reads as the one shown unless another is asked for.
        $this->page($this->alice, ['perimetre' => 'tout'])->assertSee('Périmètre accessible : ce que vous voyez')->assertSee($this->euros('261 810,19'));

        // On 31 January: 4 500,00 + 3 000,00 on current accounts, 5 075,00 of savings, the portfolio as valued that day and
        // the house as valued on 1 January — never a later valuation —; both loans whole, nothing of them paid yet.
        $this->page($this->alice, ['date' => '2026-01-31'])
            ->assertSeeInOrder(['Patrimoine au 31/01/2026', 'Patrimoine brut', $this->euros('272 575,00'), 'Dettes', $this->euros('16 000,00'), 'Patrimoine net', $this->euros('256 575,00')])
            ->assertSeeInOrder(['Comptes courants', $this->euros('7 500,00'), 'Compte commun', $this->euros('3 000,00'), 'Courant Alice', $this->euros('4 500,00'), 'Épargne', $this->euros('5 075,00'),
                'PEA exemple', 'valorisation du 31/01/2026', $this->euros('10 000,00'), 'Maison exemple', 'valorisation du 01/01/2026', $this->euros('250 000,00'),
                'Prêt auto', "d'après les paiements", $this->euros('6 000,00'), 'Prêt immobilier commun', "d'après les paiements", $this->euros('10 000,00')], false)
            ->assertDontSee('— estimation')->assertDontSee('actualisé depuis le constat')->assertDontSee('valorisation du 30/04/2026')->assertDontSee(self::REFUSED, false)
            // And another day chosen from the page: the end of April.
            ->set('date', '2026-04-30')
            ->assertSeeInOrder(['Patrimoine au 30/04/2026', 'Patrimoine brut', $this->euros('269 106,79'), 'Dettes', $this->euros('12 096,60'), 'Patrimoine net', $this->euros('257 010,19')])
            ->assertSeeInOrder(['Prêt auto', 'constaté le 30/04/2026', $this->euros('4 550,00')]);

        // A day to come, a day that is none, a text: today is shown, and the page says so — until a day is chosen again.
        foreach (['2026-06-16', '2026-02-30', 'hier', '1899-12-31', '2026-6-1'] as $wrong) {
            $this->page($this->alice, ['date' => $wrong])->assertSee(self::REFUSED, false)->assertSeeInOrder(['Patrimoine au 15/06/2026', $this->euros('272 906,79'), $this->euros('11 096,60'), $this->euros('261 810,19')]);
        }
        $this->page($this->alice)->assertDontSee(self::REFUSED, false)->set('date', '2026-06-16')->assertSee(self::REFUSED, false)->assertSee('Patrimoine au 15/06/2026')
            ->set('date', '2026-05-31')->assertDontSee(self::REFUSED, false)->assertSee('Patrimoine au 31/05/2026')
            ->set('date', '')->assertDontSee(self::REFUSED, false)->assertSee('Patrimoine au 15/06/2026');

        // Every table is in a frame that scrolls, and never widens the page. With an asset open they are eleven: what is
        // owned, what is owed, the assets, the valuations, the comparison, the months, the years, and four for the savings.
        $wide = (string) $this->get('/patrimoine?actif='.$this->pea->id)->assertOk()->assertSee('PEA exemple — valorisations')->getContent();
        $this->assertSame([11, 11, 11], [substr_count($wide, '<table'), preg_match_all(self::FRAME, $wide), preg_match_all('/<\/table>\s*<\/div>/', $wide)]);

        // Reading writes nothing: neither a line, nor an asset, nor a valuation.
        $this->assertSame([$register, $stored], [$this->register(), $this->stored()]);
    }

    public function test_what_is_not_known_is_listed_as_missing_and_never_shown_as_zero(): void
    {
        Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Compte sans solde']);
        $this->asset('Tableau exemple', AssetType::Other, '2026-03-01', false);

        // Today: an account whose balance is not known and an asset never valued. The sums are those of what is known —
        // the same as without them —, and say so.
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['Patrimoine au 15/06/2026', 'Patrimoine incomplet.', "2 élément(s) de ce périmètre n'ont pas de valeur connue à cette date. Ils ne sont pas comptés pour zéro :",
                'Compte « Compte sans solde » : aucun solde initial n’est renseigné : son solde n’est pas connu.',
                'Actif « Tableau exemple » : aucune valorisation au 15/06/2026 ni avant : sa valeur n’est pas connue.',
                'Patrimoine brut', $this->euros('272 906,79'), 'incomplet', 'Dettes', $this->euros('11 096,60'), 'incomplet', 'Patrimoine net', $this->euros('261 810,19'), 'incomplet'], false)
            ->assertSeeInOrder(['<h2>Actifs hors comptes bancaires</h2>', 'Tableau exemple', 'Autre', 'Privé', 'depuis le 01/03/2026', 'inconnue', 'aucune valorisation à cette date'], false)
            // Each is named in its class, for no amount. The current accounts are known in part — 1 700,00 + 431,79 —;
            // of the other assets nothing is known: no figure, never 0,00. No overdraft is known, and none is said to be nil.
            ->assertSeeInOrder(['<h2>Ce qui est possédé</h2>', 'Comptes courants', $this->euros('2 131,79'), 'incomplet', 'Compte commun', $this->euros('431,79'), 'Courant Alice', $this->euros('1 700,00'),
                'Compte sans solde', 'aucun solde initial n’est renseigné : son solde n’est pas connu', '<span class="unknown">inconnu</span>', 'Épargne', $this->euros('5 175,00'),
                'Autres actifs', '<span class="unknown">inconnu</span>', 'Tableau exemple', 'aucune valorisation au 15/06/2026 ni avant : sa valeur n’est pas connue', '<span class="unknown">inconnue</span>',
                'Patrimoine brut', $this->euros('272 906,79'), 'incomplet',
                '<h2>Ce qui est dû</h2>', 'Découverts', 'aucun découvert connu', 'Crédits', $this->euros('11 096,60'), 'Dettes', $this->euros('11 096,60'), 'incomplet', '<h2>Actifs hors comptes bancaires</h2>'], false)
            ->assertSeeInOrder(["Une somme dont rien n'est connu n'est pas chiffrée : elle est dite inconnue, jamais 0,00 €.", 'il peut être à découvert : les dettes ne sont alors jamais dites complètes.', 'Patrimoine brut'], false)
            ->assertSeeInOrder([self::NOT_COMPARABLE, 'Le patrimoine au 31/05/2026 est incomplet : 2 élément(s) manquant(s).', 'Le patrimoine au 15/06/2026 est incomplet : 2 élément(s) manquant(s).'])
            ->assertSee('Patrimoine incomplet à cette date : somme des seuls éléments connus');
        // The account is named twice: among what is missing, and in its class.
        $this->assertSame(2, substr_count($page->html(), 'Compte sans solde'));
        // What is known of each sum, as the tiles say it: nothing is said complete that is not.
        $this->assertSame([$this->euros('272 906,79').' incomplet', $this->euros('11 096,60').' incomplet', $this->euros('261 810,19').' incomplet'], $this->tiles($page));

        // At the end of February the asset is not followed yet: neither counted, nor missing.
        $this->page($this->alice, ['date' => '2026-02-28'])
            ->assertSeeInOrder(['Patrimoine incomplet.', "1 élément(s) de ce périmètre n'ont pas de valeur connue à cette date.", 'Compte « Compte sans solde »', 'Patrimoine brut', $this->euros('271 218,93'), 'incomplet'], false)
            ->assertSeeInOrder(['Tableau exemple', 'depuis le 01/03/2026', 'hors patrimoine à cette date'])
            ->assertDontSee('Actif « Tableau exemple »');

        // On 15 January the portfolio is followed and not valued yet — its first valuation is of the 31st, and a later
        // valuation never counts. Known: 2 000,00 + 3 000,00 + 5 075,00 + 250 000,00 owned; 10 000,00 + 6 000,00 owed.
        $this->page($this->alice, ['date' => '2026-01-15'])
            ->assertSeeInOrder(["2 élément(s) de ce périmètre n'ont pas de valeur connue à cette date.", 'Compte « Compte sans solde »', 'Actif « PEA exemple » : aucune valorisation au 15/01/2026 ni avant : sa valeur n’est pas connue.',
                'Patrimoine brut', $this->euros('260 075,00'), 'incomplet', 'Dettes', $this->euros('16 000,00'), 'incomplet', 'Patrimoine net', $this->euros('244 075,00'), 'incomplet'], false)
            // The portfolio is named in its class, for no amount; what it is valued at later is nowhere.
            ->assertSeeInOrder(['<h2>Ce qui est possédé</h2>', 'Portefeuilles de titres', '<span class="unknown">inconnu</span>', 'PEA exemple', 'aucune valorisation au 15/01/2026 ni avant : sa valeur n’est pas connue',
                '<span class="unknown">inconnue</span>', 'Immobilier', $this->euros('250 000,00'), 'Patrimoine brut', $this->euros('260 075,00'), 'incomplet'], false)
            ->assertDontSee($this->euros('10 600,00'));

        // Before any opening balance, nothing is known: no sum is shown, and none is zero. Nothing is owed that is
        // known either — neither a loan, nor an overdraft —, which is not said to be no debt: a balance may be one.
        $early = $this->page($this->alice, ['date' => '2025-11-30'])
            ->assertSeeInOrder(["4 élément(s) de ce périmètre n'ont pas de valeur connue à cette date.", 'Compte « Compte commun » : son solde n’est pas connu avant son solde initial du 31/12/2025.',
                'Compte « Compte sans solde » : aucun solde initial n’est renseigné : son solde n’est pas connu.', 'Compte « Courant Alice » : son solde n’est pas connu avant son solde initial du 31/12/2025.',
                'Compte « Livret Alice » : son solde n’est pas connu avant son solde initial du 31/12/2025.',
                'Patrimoine brut', 'inconnu', 'Dettes', 'aucune dette connue', 'Patrimoine net', 'inconnu',
                '<h2>Ce qui est possédé</h2>', 'Comptes courants', '<span class="unknown">inconnu</span>', 'Compte commun', 'son solde n’est pas connu avant son solde initial du 31/12/2025', 'Compte sans solde', 'Courant Alice',
                'Épargne', '<span class="unknown">inconnu</span>', 'Livret Alice', 'Patrimoine brut', '<span class="unknown">inconnu</span>',
                '<h2>Ce qui est dû</h2>', 'Aucune dette connue dans ce périmètre à cette date : aucun crédit en cours, aucun découvert connu.',
                "Le solde d'un compte n'est pas connu : il peut être à découvert, et les dettes ne sont donc pas dites nulles."], false)
            ->assertDontSee('Non calculé')->assertDontSee('ni crédit en cours, ni découvert')->assertDontSee('<strong>'.$this->euros('0,00'), false);
        $this->assertSame(['inconnu', 'aucune dette connue', 'inconnu'], $this->tiles($early));
        // Nothing of that day is a figure: neither in the tiles, nor in what is owned, nor in what is owed.
        $this->assertStringNotContainsString('€', Str::between($early->html(), '<div class="tiles wide trio">', '<h2>Actifs hors comptes bancaires</h2>'));

        // The home page says it too, and counts nothing for zero.
        $this->home($this->alice)
            ->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('261 810,19'), 'incomplet', 'Incomplet : 2 élément(s) sans valeur connue, qui ne sont pas comptés pour zéro.']);

        // Somebody who follows nothing and belongs to no household: one perimeter, nothing to choose, and no sum.
        $this->page($this->admin)
            ->assertSeeInOrder(['Périmètre privé : vos comptes privés', "Vous n'appartenez à aucun foyer : il n'y a pas de patrimoine commun.", "Aucun compte, aucun actif et aucun crédit n'est suivi dans ce périmètre à cette date.",
                'Patrimoine brut', 'aucun élément', 'Dettes', 'aucun élément', 'Patrimoine net', 'aucun élément', "Aucun actif hors compte bancaire n'est suivi dans ce périmètre.", "Aucun compte d'épargne dans ce périmètre."], false)
            ->assertDontSee('wealth-scope')->assertDontSee('Patrimoine incomplet.')->assertDontSee('Périmètre accessible')->assertDontSee('Périmètre commun');
        foreach (['accessible', 'common'] as $none) {
            $this->page($this->admin, ['perimetre' => $none])->assertSee('Périmètre privé : vos comptes privés')->assertDontSee('Périmètre accessible')->assertDontSee('Périmètre commun')->assertDontSee('Maison exemple');
        }
    }

    public function test_a_folded_table_says_how_many_of_its_figures_are_incomplete(): void
    {
        // Everything known: the folded table of the year ends warns of nothing.
        $this->page($this->alice)->assertSee('Patrimoine à la fin de chaque année')->assertDontSee('incomplète(s) ou inconnue(s)');

        // An account whose balance is never known: each year end it belongs to is incomplete, and the title of the folded
        // table says how many — the warning is never folded away with the table.
        Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Compte sans solde']);
        $html = $this->page($this->alice)->html();
        preg_match('/<summary>Patrimoine à la fin de chaque année.*?<\/details>/s', $html, $table);
        preg_match('/^<summary>[^<]*(?:<!--.*?-->\s*)?<span class="error">— (\d+) fin\(s\) d\'année incomplète\(s\) ou inconnue\(s\)<\/span>/', $table[0], $count);
        $this->assertNotEmpty($count, 'The title of the folded table names its incomplete year ends.');
        $this->assertGreaterThan(0, (int) $count[1]);
        // As many as the rows whose net wealth, the last cell, is incomplete or unknown.
        preg_match_all('/<tr>.*?<\/tr>/s', explode('<tbody>', $table[0])[1], $rows);
        $short = array_filter($rows[0], function (string $row): bool {
            preg_match_all('/<td class="amount">(.*?)<\/td>/s', $row, $cells);

            return preg_match('/incomplet|inconnu/', end($cells[1])) === 1;
        });
        $this->assertSame((int) $count[1], count($short));
    }

    public function test_an_overdraft_is_owed_once_and_a_negative_net_wealth_is_shown_as_it_is(): void
    {
        // Carol's only account held 9 999,99; 12 000,00 leave it on 1 June: 2 000,01 overdrawn.
        $this->actingAs($this->carol);
        $this->line($this->carolCourant, '2026-06-01', -1200000, 'Opq');

        $this->page($this->carol)
            ->assertSeeInOrder(['Patrimoine au 15/06/2026', 'Patrimoine brut', $this->euros('0,00'), 'Dettes', $this->euros('2 000,01'), 'Patrimoine net', '-'.$this->euros('2 000,01'),
                '<h2>Ce qui est possédé</h2>', 'Aucun élément possédé dans ce périmètre à cette date.',
                '<h2>Ce qui est dû</h2>', 'Découverts', $this->euros('2 000,01'), 'Courant Carol', 'solde calculé', $this->euros('2 000,01'), 'Dettes', $this->euros('2 000,01'),
                "Un découvert est le solde négatif d'un compte : il est compté en dette, et n'est pas retranché une seconde fois de ce qui est possédé."], false)
            // Since the end of May: 9 999,99 less on the side of what is owned, 2 000,01 more owed — 12 000,00 less in all.
            ->assertSeeInOrder(['Du 31/05/2026 au 15/06/2026', 'Soldes bancaires (comptes courants et épargne, soldes positifs)', $this->euros('9 999,99'), $this->euros('0,00'), '-'.$this->euros('9 999,99'),
                'dont découverts', $this->euros('0,00'), $this->euros('2 000,01'), '+'.$this->euros('2 000,01'), 'Patrimoine net', $this->euros('9 999,99'), '-'.$this->euros('2 000,01'), '-'.$this->euros('12 000,00')])
            ->assertDontSee('Patrimoine incomplet.')->assertDontSee('Comptes courants')->assertDontSee(self::NOT_COMPARABLE);
        $this->home($this->carol)->assertSeeInOrder(['Patrimoine net au 15/06/2026', '-'.$this->euros('2 000,01')])->assertDontSee('Incomplet :');
    }

    public function test_an_asset_is_entered_valued_corrected_archived_and_brought_back_from_the_page(): void
    {
        $register = $this->register();

        // Entered: nothing is asked but a name, what it is, whose it is and since when — and the page says what is in the wealth already.
        $page = $this->page($this->alice)->assertDontSee('Nouvel actif')->call('startCreating')
            ->assertSeeInOrder(['Nouvel actif', 'Privé : vous seul le voyez', 'Commun au foyer : chaque membre le voit et peut le modifier',
                "Un compte bancaire ou d'épargne suivi dans", 'Gestion des comptes</a>', 'fait déjà partie du patrimoine, par son solde : ne le saisissez pas ici, il serait compté deux fois.', 'Suivre cet actif'], false)
            ->assertSet('form.sharing', 'private')
            ->set(['form.name' => '  Assurance-vie exemple ', 'form.type' => 'life_insurance', 'form.followed_from' => '2026-02-01'])->call('save')->assertHasNoErrors();
        $asset = Asset::query()->where('name', 'Assurance-vie exemple')->sole();
        $this->assertSame([$this->alice->id, null, AssetType::LifeInsurance, '2026-02-01', null, $this->alice->id], [$asset->user_id, $asset->household_id, $asset->type, $asset->followed_from->toDateString(), $asset->ended_on, $asset->created_by]);
        // Without a valuation its value is not known: it is missing, and the sums are those of everything else.
        $page->assertSet('openId', $asset->id)->assertSet('editing', '')
            ->assertSee('« Assurance-vie exemple » est suivi à partir du 01/02/2026, pour vous seul. Saisissez sa première valorisation : sans elle, sa valeur est inconnue — jamais comptée pour zéro — et le patrimoine est dit incomplet. Aucune opération n’est créée.')
            ->assertSeeInOrder(['Patrimoine incomplet.', 'Actif « Assurance-vie exemple » : aucune valorisation au 15/06/2026 ni avant : sa valeur n’est pas connue.', $this->euros('272 906,79'), 'incomplet', $this->euros('261 810,19'), 'incomplet',
                'Assurance-vie exemple — valorisations', "Aucune valorisation n'est saisie : la valeur de cet actif est inconnue, et le patrimoine qui le contient est incomplet.", 'Ajouter la valorisation',
                "À une date donnée, la valeur retenue est la dernière valorisation de ce jour ou d'avant, jamais une valorisation postérieure."], false);

        // Valued 12 345,67 at the end of March: 272 906,79 + 12 345,67 owned, and as much more of net wealth.
        $page->set(['valuation.on' => '2026-03-31', 'valuation.value' => '12 345,67'])->call('saveValuation', $asset->id)->assertHasNoErrors()
            ->assertSee('Valorisation enregistrée : « Assurance-vie exemple » vaut '.$this->euros('12 345,67').' à la fin du 31/03/2026. Aucune opération n’est créée : une valorisation n’est ni un revenu ni une dépense, et aucun total de revenus, de dépenses ou de liquidités ne change.')
            ->assertSet('valuation', ['on' => '', 'value' => ''])
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('285 252,46'), 'Dettes', $this->euros('11 096,60'), 'Patrimoine net', $this->euros('274 155,86'),
                'Assurance-vie', $this->euros('12 345,67'), 'Assurance-vie exemple', 'valorisation du 31/03/2026', $this->euros('12 345,67')])
            ->assertDontSee('Patrimoine incomplet.');
        $first = AssetValuation::query()->where('asset_id', $asset->id)->sole();
        $this->assertSame(['2026-03-31', 1234567, $this->alice->id], [$first->valued_on->toDateString(), $first->value_cents, $first->created_by]);

        // Corrected: it was of 15 April. Its amount comes back as it was typed, and stays what it was.
        $page->call('startValuing', $first->id)->assertSet('valuingId', $first->id)->assertSet('valuation', ['on' => '2026-03-31', 'value' => "12\u{202F}345,67"])->assertSee('Enregistrer la correction')
            ->set('valuation.on', '2026-04-15')->call('saveValuation', $asset->id)->assertHasNoErrors()->assertSet('valuingId', '')
            ->assertSee('Valorisation corrigée : « Assurance-vie exemple » vaut '.$this->euros('12 345,67').' à la fin du 15/04/2026.')
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('285 252,46'), 'Patrimoine net', $this->euros('274 155,86'), 'Assurance-vie exemple', 'valorisation du 15/04/2026']);
        $this->assertSame([1, '2026-04-15', 1234567], [AssetValuation::query()->where('asset_id', $asset->id)->count(), $first->refresh()->valued_on->toDateString(), $first->value_cents]);
        // On 10 April it is followed and no valuation is of that day or before: missing, among sums worked out by hand —
        // 2 700,00 + 431,79 + 5 375,00 + 10 000,00 + 250 000,00 owned; 7 546,60 + 4 500,00 owed.
        $page->set('date', '2026-04-10')
            ->assertSeeInOrder(['Patrimoine incomplet.', 'Actif « Assurance-vie exemple » : aucune valorisation au 10/04/2026 ni avant : sa valeur n’est pas connue.',
                'Patrimoine brut', $this->euros('268 506,79'), 'incomplet', 'Dettes', $this->euros('12 046,60'), 'incomplet', 'Patrimoine net', $this->euros('256 460,19'), 'incomplet'])
            ->set('date', '');

        // A second valuation — 13 000,00 at the end of May —, then taken back: entered by mistake.
        $page->set(['valuation.on' => '2026-05-31', 'valuation.value' => '13000'])->call('saveValuation', $asset->id)->assertHasNoErrors()
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('285 906,79'), 'Patrimoine net', $this->euros('274 810,19'), 'Assurance-vie exemple — valorisations', '31/05/2026', $this->euros('13 000,00'), '15/04/2026', $this->euros('12 345,67')]);
        $second = AssetValuation::query()->where('asset_id', $asset->id)->where('valued_on', '2026-05-31')->sole();
        $page->call('removeValuation', $second->id)->assertHasNoErrors()
            ->assertSee('Valorisation du 31/05/2026 retirée : la valeur de l’actif est relue sans elle. Ce qu’elle disait reste dans l’historique de l’actif.')
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('285 252,46'), 'Patrimoine net', $this->euros('274 155,86')]);
        $this->assertSame([$first->id], AssetValuation::query()->where('asset_id', $asset->id)->pluck('id')->all());

        // Its name and what it is are corrected; whose it is never changes.
        $page->call('startEditing', $asset->id)->assertSet('editing', $asset->id)
            ->assertSet('form', ['name' => 'Assurance-vie exemple', 'type' => 'life_insurance', 'sharing' => 'private', 'followed_from' => '2026-02-01'])
            ->assertSee("Modifier l'actif")->assertSeeInOrder(['value="Privé" disabled', "L'appartenance — privé ou commun au foyer — se choisit à la création et ne change plus."], false)
            ->assertDontSee('Privé : vous seul le voyez')
            ->set(['form.name' => 'Contrat exemple', 'form.type' => 'investment', 'form.sharing' => 'common'])->call('save')->assertHasNoErrors()
            ->assertSee('« Contrat exemple » est modifié.')->assertSet('editing', '')
            ->assertSeeInOrder(['Placements financiers', $this->euros('12 345,67'), 'Contrat exemple', 'valorisation du 15/04/2026'])
            ->assertDontSee('<th>Assurance-vie</th>', false);
        $this->assertSame(['Contrat exemple', AssetType::Investment, $this->alice->id, null], [$asset->refresh()->name, $asset->type, $asset->user_id, $asset->household_id]);

        // Archived from 1 June: no longer part of the wealth from that day, still part of it before.
        $page->set('archivedOn', '2026-06-01')->call('archive', $asset->id)->assertHasNoErrors()->assertSet('archivedOn', '')
            ->assertSee('« Contrat exemple » est archivé à partir du 01/06/2026 : il n’est plus compté dans le patrimoine depuis ce jour, et le reste avant. Ses valorisations et son historique sont conservés ; il se réactive à tout moment.')
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('272 906,79'), 'Dettes', $this->euros('11 096,60'), 'Patrimoine net', $this->euros('261 810,19'),
                'Contrat exemple', 'archivé à partir du 01/06/2026', 'hors patrimoine à cette date',
                "Archivé à partir du 01/06/2026 : il n'est plus compté dans le patrimoine depuis ce jour.", "Réactiver l'actif"], false)
            ->assertDontSee('Patrimoine incomplet.')->assertDontSee('<th>Placements financiers</th>', false)->assertDontSee("Archiver l'actif", false)
            // At the end of May: 273 406,79 + 12 345,67 owned, 11 596,60 owed.
            ->set('date', '2026-05-31')->assertSeeInOrder(['Patrimoine brut', $this->euros('285 752,46'), 'Dettes', $this->euros('11 596,60'), 'Patrimoine net', $this->euros('274 155,86'), 'Placements financiers', $this->euros('12 345,67')])
            ->set('date', '');
        $this->assertSame('2026-06-01', $asset->refresh()->ended_on?->toDateString());

        // Brought back: counted again, as if it had never left.
        $page->call('reactivate', $asset->id)->assertHasNoErrors()
            ->assertSee('« Contrat exemple » est réactivé : il est de nouveau compté dans le patrimoine.')
            ->assertSeeInOrder(['Patrimoine brut', $this->euros('285 252,46'), 'Patrimoine net', $this->euros('274 155,86'), "Archiver l'actif"], false);
        $this->assertNull($asset->refresh()->ended_on);

        // Everything that was decided is read under the asset, with who decided it; the detail closes and opens again.
        $page->assertSeeInOrder(["Historique de l'actif",
            '15/06/2026 12:00 — actif créé : « Assurance-vie exemple », assurance-vie, suivi à partir du 01/02/2026, privé, par Alice Martin',
            'valorisation ajoutée : '.$this->euros('12 345,67').' au 31/03/2026, par Alice Martin',
            'valorisation corrigée : '.$this->euros('12 345,67').' au 31/03/2026 devient '.$this->euros('12 345,67').' au 15/04/2026, par Alice Martin',
            'valorisation ajoutée : '.$this->euros('13 000,00').' au 31/05/2026, par Alice Martin',
            'valorisation retirée : '.$this->euros('13 000,00').' au 31/05/2026, par Alice Martin',
            'actif modifié : nom : « Assurance-vie exemple » devient « Contrat exemple » ; nature : assurance-vie devient placement financier, par Alice Martin',
            'actif archivé à partir du 01/06/2026, par Alice Martin', 'actif réactivé : il était archivé à partir du 01/06/2026, par Alice Martin'], false)
            ->call('open', $asset->id)->assertSet('openId', '')->assertDontSee('— valorisations')->assertDontSee("Historique de l'actif", false)
            ->call('open', $asset->id)->assertSet('openId', $asset->id)->assertSee('Contrat exemple — valorisations');
        $this->assertSame(8, count($asset->refresh()->history));

        // An asset common to the household, entered while reading what is private: it is shown where it is.
        $this->page($this->alice, ['perimetre' => 'common'])->call('startCreating')->assertSet('form.sharing', 'common');
        $this->page($this->alice, ['perimetre' => 'private'])->call('startCreating')->assertSet('form.sharing', 'private')
            ->set(['form.name' => 'Garage exemple', 'form.type' => 'real_estate', 'form.sharing' => 'common', 'form.followed_from' => '2026-05-01'])->call('save')->assertHasNoErrors()
            ->assertSet('scope', 'accessible')
            ->assertSee('« Garage exemple » est suivi à partir du 01/05/2026, en commun avec votre foyer.')
            ->assertSeeInOrder(['Garage exemple', 'Immobilier', 'Commun au foyer', 'depuis le 01/05/2026', 'inconnue']);
        $garage = Asset::query()->where('name', 'Garage exemple')->sole();
        $this->assertSame([null, $this->household->id, $this->alice->id], [$garage->user_id, $garage->household_id, $garage->created_by]);

        // Not one line of the register was written, changed or removed by any of it.
        $this->assertSame($register, $this->register());
    }

    public function test_what_is_typed_wrong_is_refused_on_its_field_and_writes_nothing(): void
    {
        [$register, $stored] = [$this->register(), $this->stored()];
        $typed = ['form.name' => 'Bien exemple', 'form.type' => 'other', 'form.sharing' => 'private', 'form.followed_from' => '2026-03-01'];

        // The asset itself.
        foreach ([
            [['form.name' => '   '], 'form.name', 'Donnez un nom à l’actif.'],
            [['form.name' => ['Bien']], 'form.name', 'Donnez un nom à l’actif.'],
            [['form.name' => str_repeat('a', 81)], 'form.name', 'Le nom d’un actif tient en 80 caractères.'],
            [['form.type' => 'yacht'], 'form.type', 'Choisissez la nature de l’actif.'],
            [['form.type' => 'checking'], 'form.type', 'Choisissez la nature de l’actif.'],
            [['form.sharing' => 'everyone'], 'form.sharing', 'Choisissez si l’actif est privé ou commun au foyer.'],
            [['form.followed_from' => ''], 'form.followed_from', 'Indiquez la date de début du suivi.'],
            [['form.followed_from' => '01/03/2026'], 'form.followed_from', 'Indiquez la date de début du suivi.'],
            [['form.followed_from' => '2026-02-30'], 'form.followed_from', 'Indiquez la date de début du suivi.'],
            [['form.followed_from' => '2026-06-16'], 'form.followed_from', 'Le suivi d’un actif commence aujourd’hui au plus tard : rien n’est suivi pour un jour à venir.'],
        ] as [$wrong, $field, $message]) {
            $this->page($this->alice)->call('startCreating')->set($wrong + $typed)->call('save')->assertHasErrors($field)->assertSee($message)->assertSet('editing', 'new')->assertSee('Nouvel actif');
        }
        // A control character is no part of a name — neither the one the database refuses in the history it keeps, nor a
        // line break, nor any other —: refused on the field like a name too long, whether the asset is new or corrected.
        foreach (["Bien\u{0000}exemple", "Bien\nexemple", "Bien\texemple", "Bien\u{001F}exemple", "Bien\u{007F}exemple"] as $name) {
            $this->page($this->alice)->call('startCreating')->set(['form.name' => $name] + $typed)->call('save')->assertHasErrors(['form.name' => 'not_regex'])
                ->assertSee('Le nom d’un actif tient en 80 caractères.')->assertSet('editing', 'new')->assertSee('Nouvel actif');
            $this->page($this->alice)->call('startEditing', $this->pea->id)->set('form.name', $name)->call('save')->assertHasErrors(['form.name' => 'not_regex'])
                ->assertSee('Le nom d’un actif tient en 80 caractères.')->assertSet('editing', $this->pea->id);
        }
        // Nothing is being entered: saving is no request of this page; and an identifier that names nothing finds nothing.
        $this->page($this->alice)->call('save')->assertNotFound();
        foreach ([['startEditing', ['abc']], ['startEditing', [(string) Str::uuid()]], ['saveValuation', [(string) Str::uuid()]], ['startValuing', ['1']], ['removeValuation', [(string) Str::uuid()]],
            ['archive', ['']], ['reactivate', [(string) Str::uuid()]], ['startValuing', [$this->pea->id]], ['saveValuation', [$this->pea->valuations()->firstOrFail()->id]]] as [$action, $arguments]) {
            $this->page($this->alice)->call($action, ...$arguments)->assertNotFound();
        }
        $this->page($this->alice)->call('open', 'abc')->assertSet('openId', '')->call('open', (string) Str::uuid())->assertDontSee('— valorisations');
        // The day it is followed from never follows a valuation already entered.
        $this->page($this->alice)->call('startEditing', $this->pea->id)->set('form.followed_from', '2026-02-15')->call('save')->assertHasErrors('wealth')
            ->assertSee('Le début du suivi ne suit pas une valorisation déjà saisie (31/01/2026) : corrigez ou retirez d’abord cette valorisation.');

        // A valuation: a day, today at the latest and never before the asset is followed; an amount, zero or more; one for a day.
        foreach ([
            [['valuation.on' => '', 'valuation.value' => '100'], 'valuation.on', 'Indiquez la date de la valorisation.'],
            [['valuation.on' => 'demain', 'valuation.value' => '100'], 'valuation.on', 'Indiquez la date de la valorisation.'],
            [['valuation.on' => '2026-06-16', 'valuation.value' => '100'], 'valuation.on', 'Une valorisation porte sur aujourd’hui au plus tard : une valeur à venir ne se constate pas.'],
            [['valuation.on' => '2026-06-01', 'valuation.value' => ''], 'valuation.value', 'Indiquez la valeur de l’actif à cette date.'],
            [['valuation.on' => '2026-06-01', 'valuation.value' => 'beaucoup'], 'valuation.value', 'Montant invalide : chiffres et deux décimales au plus, par exemple 1 234,56.'],
            [['valuation.on' => '2026-06-01', 'valuation.value' => '10,555'], 'valuation.value', 'Montant invalide : chiffres et deux décimales au plus, par exemple 1 234,56.'],
            [['valuation.on' => '2026-06-01', 'valuation.value' => '-5'], 'wealth', 'Une valorisation est positive ou nulle, et de '.$this->euros('100 000 000 000,00').' au plus.'],
            [['valuation.on' => '2025-12-31', 'valuation.value' => '100'], 'wealth', 'Une valorisation ne précède pas le début du suivi de l’actif (01/01/2026).'],
            [['valuation.on' => '2026-04-30', 'valuation.value' => '100'], 'wealth', 'Une valorisation existe déjà au 30/04/2026 : corrigez-la, ou retirez-la d’abord.'],
        ] as [$wrong, $field, $message]) {
            $this->page($this->alice, ['actif' => $this->pea->id])->set($wrong)->call('saveValuation', $this->pea->id)->assertHasErrors($field)->assertSee($message);
        }
        // A correction that would put two valuations on one day; and a valuation of another asset said to be of this one.
        $january = $this->pea->valuations()->where('valued_on', '2026-01-31')->sole();
        $this->page($this->alice, ['actif' => $this->pea->id])->call('startValuing', $january->id)->set('valuation.on', '2026-04-30')->call('saveValuation', $this->pea->id)->assertHasErrors('wealth')
            ->assertSee('Une valorisation existe déjà au 30/04/2026 : corrigez-la, ou retirez-la d’abord.');
        $this->page($this->alice, ['actif' => $this->maison->id])->set(['valuingId' => $january->id, 'valuation.on' => '2026-06-01', 'valuation.value' => '1'])->call('saveValuation', $this->maison->id)->assertNotFound();

        // Archived from a day: today at the latest, and never before the asset is followed; brought back only when archived.
        $this->page($this->alice, ['actif' => $this->pea->id])->set('archivedOn', '2026-06-16')->call('archive', $this->pea->id)->assertHasErrors('archivedOn')->assertSee('Un actif s’archive à partir d’aujourd’hui au plus tard.');
        $this->page($this->alice, ['actif' => $this->pea->id])->set('archivedOn', 'un jour')->call('archive', $this->pea->id)->assertHasErrors('archivedOn')->assertSee('Date d’archivage invalide.');
        $this->page($this->alice, ['actif' => $this->pea->id])->set('archivedOn', '2025-12-31')->call('archive', $this->pea->id)->assertHasErrors('wealth')->assertSee('Un actif ne s’archive pas avant le début de son suivi (01/01/2026).');
        $this->page($this->alice)->call('reactivate', $this->pea->id)->assertHasErrors('wealth')->assertSee('Cet actif n’est pas archivé.');

        // Without a household there is nothing common: the choice is not offered, and is refused when it is sent all the same.
        $this->page($this->admin)->call('startCreating')->assertSeeInOrder(['Nouvel actif', 'value="Privé" disabled'], false)->assertDontSee('Commun au foyer')
            ->set(['form.sharing' => 'common'] + $typed)->call('save')->assertHasErrors('wealth')->assertSee('Un actif commun appartient à un foyer : vous n’appartenez à aucun foyer.');

        // Nothing of all that was kept.
        $this->assertSame([$register, $stored], [$this->register(), $this->stored()]);
        $this->assertSame(3, DB::table('assets')->count());
    }

    public function test_the_evolution_and_the_history_say_what_changed_and_when_two_days_do_not_compare(): void
    {
        [$register, $stored] = [$this->register(), $this->stored()];

        // Since the end of the month before, unless another day is asked for. At the end of May: 2 200,00 + 431,79 + 5 175,00
        // on the accounts, 10 600,00 + 255 000,00 of other assets, 7 546,60 + 4 050,00 owed. Since then one instalment of
        // 500,00 left the current account and repaid as much: the net wealth did not move.
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['<h2>Évolution</h2>', 'Comparer avec le', 'Du 31/05/2026 au 15/06/2026 (sans autre choix : la fin du mois précédent).',
                "Un changement de valeur n'est ni un revenu, ni une dépense", 'Au 31/05/2026', 'Au 15/06/2026', 'Variation',
                'Soldes bancaires (comptes courants et épargne, soldes positifs)', $this->euros('7 806,79'), $this->euros('7 306,79'), '-'.$this->euros('500,00'),
                'Valeur des autres actifs', $this->euros('265 600,00'), $this->euros('265 600,00'), $this->euros('0,00'),
                'Patrimoine brut', $this->euros('273 406,79'), $this->euros('272 906,79'), '-'.$this->euros('500,00'),
                'dont découverts', $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'),
                'dont crédits', $this->euros('11 596,60'), $this->euros('11 096,60'), '-'.$this->euros('500,00'),
                'Dettes', $this->euros('11 596,60'), $this->euros('11 096,60'), '-'.$this->euros('500,00'),
                'Patrimoine net', $this->euros('261 810,19'), $this->euros('261 810,19'), $this->euros('0,00')], false)
            ->assertDontSee(self::NOT_COMPARABLE);

        // Month after month — each point a state of its own, worked out by hand in WealthCase —, then year after year.
        $page->assertSeeInOrder(['Patrimoine net à la fin de chaque mois', '<svg class="chart"', 'aria-label="Patrimoine net à la fin de chaque mois"',
            '<title>Patrimoine net au 30/06/2025 : inconnu</title>', '<title>Patrimoine net au 31/12/2025 : '.$this->euros('10 000,00').'</title>',
            'href="'.e(route('wealth', ['perimetre' => 'accessible', 'date' => '2026-01-31'])).'"', '<title>Patrimoine net au 31/01/2026 : '.$this->euros('256 575,00').'</title>',
            '<title>Patrimoine net au 15/06/2026 : '.$this->euros('261 810,19').'</title>', '</svg>',
            // Before the end of 2025 no balance is known: no column, no figure — and no debt that is known, which is not none.
            "Sans colonne : le patrimoine net de cette date est inconnu — il n'est ni nul, ni chiffré.",
            '30/06/2025', 'inconnu', 'aucune dette connue', 'inconnu', '30/11/2025', 'inconnu', 'aucune dette connue', 'inconnu',
            '31/12/2025', $this->euros('10 000,00'), $this->euros('0,00'), $this->euros('10 000,00'),
            '31/01/2026', $this->euros('272 575,00'), $this->euros('16 000,00'), $this->euros('256 575,00'),
            '28/02/2026', $this->euros('271 218,93'), $this->euros('14 685,60'), $this->euros('256 533,33'),
            '31/03/2026', $this->euros('269 862,86'), $this->euros('13 367,80'), $this->euros('256 495,06'),
            '30/04/2026', $this->euros('269 106,79'), $this->euros('12 096,60'), $this->euros('257 010,19'),
            '31/05/2026', $this->euros('273 406,79'), $this->euros('11 596,60'), $this->euros('261 810,19'),
            '15/06/2026', $this->euros('272 906,79'), $this->euros('11 096,60'), $this->euros('261 810,19'),
            'Patrimoine à la fin de chaque année', '31/12/2025', $this->euros('10 000,00'), $this->euros('0,00'), $this->euros('10 000,00'),
            '15/06/2026', $this->euros('272 906,79'), $this->euros('11 096,60'), $this->euros('261 810,19'),
            "tels qu'ils sont connus aujourd'hui : aucun instantané n'est conservé."], false);
        // No point is known in part: nothing is said incomplete.
        $page->assertDontSee('Patrimoine incomplet à cette date');
        // Thirteen points a month chart, each doubled by a line of figures that leads to its day.
        $html = $page->html();
        $this->assertSame(13, substr_count(Str::betweenFirst($html, 'aria-label="Patrimoine net à la fin de chaque mois"', '</svg>'), '<title>'));
        $this->assertSame([1, 2], [substr_count($html, '>31/01/2026</a>'), substr_count($html, '>31/12/2025</a>')]);

        // Against the end of 2025: only the three accounts were there — 10 000,00 —; two assets and two loans came since.
        $this->page($this->alice, ['compare' => '2025-12-31'])
            ->assertSeeInOrder(['Du 31/12/2025 au 15/06/2026', self::NOT_COMPARABLE, 'Présent(s) au 15/06/2026 et pas au 31/12/2025 : Maison exemple, PEA exemple, Prêt auto, Prêt immobilier commun.',
                'Les variations ci-dessous comparent les seuls éléments connus à chaque date.',
                'Soldes bancaires (comptes courants et épargne, soldes positifs)', $this->euros('10 000,00'), $this->euros('7 306,79'), '-'.$this->euros('2 693,21'),
                'Valeur des autres actifs', $this->euros('0,00'), $this->euros('265 600,00'), '+'.$this->euros('265 600,00'),
                'Patrimoine brut', $this->euros('10 000,00'), $this->euros('272 906,79'), '+'.$this->euros('262 906,79'),
                'dont crédits', $this->euros('0,00'), $this->euros('11 096,60'), '+'.$this->euros('11 096,60'),
                'Patrimoine net', $this->euros('10 000,00'), $this->euros('261 810,19'), '+'.$this->euros('251 810,19')])
            ->assertDontSee('est incomplet')
            // Against a day nothing is known of: said unknown, with what came since. What the three accounts are part of
            // has neither a figure nor a change; the other assets and the loans, of which there were none, start from zero.
            ->set('reference', '2025-11-30')
            ->assertSeeInOrder(['Du 30/11/2025 au 15/06/2026', self::NOT_COMPARABLE, 'Le patrimoine au 30/11/2025 est inconnu : aucun des 3 élément(s) n’a de valeur connue.', 'Présent(s) au 15/06/2026 et pas au 30/11/2025 : Maison exemple, PEA exemple, Prêt auto, Prêt immobilier commun.',
                "Les variations chiffrées comparent les seuls éléments connus à chaque date ; une somme dont rien n'est connu à l'une des deux dates n'a ni montant, ni variation.",
                'Soldes bancaires (comptes courants et épargne, soldes positifs)', 'inconnu', $this->euros('7 306,79'), '—',
                'Valeur des autres actifs', $this->euros('0,00'), $this->euros('265 600,00'), '+'.$this->euros('265 600,00'),
                'Patrimoine brut', 'inconnu', $this->euros('272 906,79'), '—',
                'dont découverts', 'aucun découvert connu', $this->euros('0,00'), '—',
                'dont crédits', $this->euros('0,00'), $this->euros('11 096,60'), '+'.$this->euros('11 096,60'),
                'Dettes', 'aucune dette connue', $this->euros('11 096,60'), '—',
                'Patrimoine net', 'inconnu', $this->euros('261 810,19'), '—', 'Patrimoine net à la fin de chaque mois'], false)
            ->assertDontSee('Les variations ci-dessous comparent')->assertDontSee("Aucune variation n'est chiffrée", false)
            // A day that is not before the one studied, or that is none: the end of the month before.
            ->set('reference', '2026-06-15')->assertSee('Du 31/05/2026 au 15/06/2026')->assertDontSee(self::NOT_COMPARABLE)
            ->set('reference', 'avant')->assertSee('Du 31/05/2026 au 15/06/2026')
            // Between two days where the same things are known: from the end of January to the end of April.
            ->set(['date' => '2026-04-30', 'reference' => '2026-01-31'])
            ->assertSeeInOrder(['Du 31/01/2026 au 30/04/2026', 'Soldes bancaires (comptes courants et épargne, soldes positifs)', $this->euros('12 575,00'), $this->euros('8 506,79'), '-'.$this->euros('4 068,21'),
                'Valeur des autres actifs', $this->euros('260 000,00'), $this->euros('260 600,00'), '+'.$this->euros('600,00'),
                'dont crédits', $this->euros('16 000,00'), $this->euros('12 096,60'), '-'.$this->euros('3 903,40'),
                'Patrimoine net', $this->euros('256 575,00'), $this->euros('257 010,19'), '+'.$this->euros('435,19')])
            ->assertDontSee(self::NOT_COMPARABLE);

        // The history of a day of 2025 stops on that day; an asset archived since is said gone.
        $this->page($this->alice, ['date' => '2025-12-31'])
            ->assertSeeInOrder(['Patrimoine au 31/12/2025', 'Du 30/11/2025 au 31/12/2025', self::NOT_COMPARABLE, 'Le patrimoine au 30/11/2025 est inconnu : aucun des 3 élément(s) n’a de valeur connue.',
                'Patrimoine à la fin de chaque année', '31/12/2025', $this->euros('10 000,00'), $this->euros('0,00'), $this->euros('10 000,00')])
            ->assertDontSee('15/06/2026')->assertDontSee('31/01/2026');
        $this->assertSame([$register, $stored], [$this->register(), $this->stored()]);
        $this->pea->archive(CarbonImmutable::parse('2026-06-10'));
        // 10 600,00 less owned than at the end of May, beyond the instalment paid.
        $this->page($this->alice)
            ->assertSeeInOrder([self::NOT_COMPARABLE, 'Présent(s) au 31/05/2026 et plus au 15/06/2026 : PEA exemple.', 'Valeur des autres actifs', $this->euros('265 600,00'), $this->euros('255 000,00'), '-'.$this->euros('10 600,00'),
                'Patrimoine net', $this->euros('261 810,19'), $this->euros('251 210,19'), '-'.$this->euros('10 600,00')]);
    }

    public function test_the_evolution_gives_neither_a_sum_nor_a_change_for_a_day_nothing_is_known_of(): void
    {
        $unquantified = "Aucune variation n'est chiffrée : à l'une de ces dates, rien n'est suivi ou rien n'a de valeur connue.";
        $partial = 'Les variations ci-dessous comparent les seuls éléments connus à chaque date.';
        $some = "Les variations chiffrées comparent les seuls éléments connus à chaque date ; une somme dont rien n'est connu à l'une des deux dates n'a ni montant, ni variation.";
        [$zero, $unknown, $none, $open, $overdrawn] = [$this->euros('0,00'), 'inconnu', 'aucun élément', 'aucune dette connue', 'aucun découvert connu'];
        // A sum known in part, as it is read: its figure, said incomplete.
        $part = fn (string $amount): string => $this->euros($amount).' incomplet';

        // A person without household and their only account: 1 234,56 on 1 June, 34,56 spent on the 10th. Read on
        // 15 June — 1 200,00 — against the end of May, when nothing is known of it: what the account is part of has no
        // sum that day, and no change — its balance, what is owned, what is owed (it may have been overdrawn) and the
        // net wealth. Other assets and loans, of which there are none on either day, are zero, exactly.
        $sacha = User::factory()->create(['name' => 'Sacha Seul']);
        $account = Account::factory()->ownedBy($sacha)->opening(123456, '2026-06-01')->create(['name' => 'Courant Sacha']);
        $this->actingAs($sacha);
        $this->line($account, '2026-06-10', -3456);
        [$register, $stored] = [$this->register(), $this->stored()];

        $page = $this->page($sacha)
            ->assertSeeInOrder(['Du 31/05/2026 au 15/06/2026', self::NOT_COMPARABLE, 'Le patrimoine au 31/05/2026 est inconnu : aucun des 1 élément(s) n’a de valeur connue.', $some, 'Au 31/05/2026'], false)
            ->assertDontSee('est incomplet')->assertDontSee($partial)->assertDontSee($unquantified, false);
        $this->assertSame($this->table('31/05/2026', [
            [$unknown, $this->euros('1 200,00'), '—'],
            [$zero, $zero, $zero],
            [$unknown, $this->euros('1 200,00'), '—'],
            [$overdrawn, $zero, '—'],
            [$zero, $zero, $zero],
            [$open, $zero, '—'],
            [$unknown, $this->euros('1 200,00'), '—'],
        ]), $this->compared($page));

        // Against a day its balance is known for, the same table gives its figures: 1 234,56, then 34,56 less.
        $known = [
            [$this->euros('1 234,56'), $this->euros('1 200,00'), '-'.$this->euros('34,56')],
            [$zero, $zero, $zero],
            [$this->euros('1 234,56'), $this->euros('1 200,00'), '-'.$this->euros('34,56')],
            [$zero, $zero, $zero],
            [$zero, $zero, $zero],
            [$zero, $zero, $zero],
            [$this->euros('1 234,56'), $this->euros('1 200,00'), '-'.$this->euros('34,56')],
        ];
        $page->set('reference', '2026-06-05')->assertSee('Du 05/06/2026 au 15/06/2026')->assertDontSee(self::NOT_COMPARABLE)->assertDontSee('est inconnu :');
        $this->assertSame($this->table('05/06/2026', $known), $this->compared($page));

        // A second account without opening balance: each day is known in part, keeps the sums of what is known of it —
        // the same figures, and their changes — and each cell says so. No overdraft is known on either day, and none is
        // said to be nil: the debts have neither a figure nor a change.
        Account::factory()->ownedBy($sacha)->create(['name' => 'Compte sans solde', 'opening_balance_cents' => null, 'opening_balance_on' => null]);
        $page = $this->page($sacha, ['compare' => '2026-06-05'])
            ->assertSeeInOrder([self::NOT_COMPARABLE, 'Le patrimoine au 05/06/2026 est incomplet : 1 élément(s) manquant(s).', 'Le patrimoine au 15/06/2026 est incomplet : 1 élément(s) manquant(s).', $some, 'Au 05/06/2026'], false)
            ->assertDontSee($unquantified, false)->assertDontSee($partial);
        $this->assertSame($this->table('05/06/2026', [
            [$part('1 234,56'), $part('1 200,00'), '-'.$this->euros('34,56')],
            [$zero, $zero, $zero],
            [$part('1 234,56'), $part('1 200,00'), '-'.$this->euros('34,56')],
            [$overdrawn, $overdrawn, '—'],
            [$zero, $zero, $zero],
            [$open, $open, '—'],
            [$part('1 234,56'), $part('1 200,00'), '-'.$this->euros('34,56')],
        ]), $this->compared($page));
        // The end of May, of which nothing at all is known, still gives no figure of what the accounts are part of.
        $page->set('reference', '2026-05-31')
            ->assertSeeInOrder([self::NOT_COMPARABLE, 'Le patrimoine au 31/05/2026 est inconnu : aucun des 2 élément(s) n’a de valeur connue.', 'Le patrimoine au 15/06/2026 est incomplet : 1 élément(s) manquant(s).', $some], false)
            ->assertDontSee($unquantified, false);
        $this->assertSame($this->table('31/05/2026', [
            [$unknown, $part('1 200,00'), '—'],
            [$zero, $zero, $zero],
            [$unknown, $part('1 200,00'), '—'],
            [$overdrawn, $overdrawn, '—'],
            [$zero, $zero, $zero],
            [$open, $open, '—'],
            [$unknown, $part('1 200,00'), '—'],
        ]), $this->compared($page));

        // Who follows nothing reads so on each day, and no change either: nothing to compare is not a difference of zero.
        $page = $this->page($this->admin)->assertDontSee(self::NOT_COMPARABLE)->assertDontSee($unquantified, false);
        $this->assertSame($this->table('31/05/2026', array_fill(0, 7, [$none, $none, '—'])), $this->compared($page));
        // An asset followed and valued since 5 June — 500,00 —: the end of May holds nothing to compare it with.
        $this->actingAs($this->admin);
        $this->asset('Bien de Dana', AssetType::Other, '2026-06-05', false, ['2026-06-05' => 50000]);
        $page = $this->page($this->admin)->assertSeeInOrder([self::NOT_COMPARABLE, 'Présent(s) au 15/06/2026 et pas au 31/05/2026 : Bien de Dana.', $unquantified], false);
        $this->assertSame($this->table('31/05/2026', [
            [$none, $zero, '—'],
            [$none, $this->euros('500,00'), '—'],
            [$none, $this->euros('500,00'), '—'],
            [$none, $zero, '—'],
            [$none, $zero, '—'],
            [$none, $zero, '—'],
            [$none, $this->euros('500,00'), '—'],
        ]), $this->compared($page));

        // The table of everything Alice sees, both days known, keeps each of its figures (worked out in the test above).
        $this->assertSame($this->table('31/05/2026', [
            [$this->euros('7 806,79'), $this->euros('7 306,79'), '-'.$this->euros('500,00')],
            [$this->euros('265 600,00'), $this->euros('265 600,00'), $zero],
            [$this->euros('273 406,79'), $this->euros('272 906,79'), '-'.$this->euros('500,00')],
            [$zero, $zero, $zero],
            [$this->euros('11 596,60'), $this->euros('11 096,60'), '-'.$this->euros('500,00')],
            [$this->euros('11 596,60'), $this->euros('11 096,60'), '-'.$this->euros('500,00')],
            [$this->euros('261 810,19'), $this->euros('261 810,19'), $zero],
        ]), $this->compared($this->page($this->alice)));

        // Reading wrote no line; the asset entered above is the only thing the database holds more of.
        $this->assertSame($register, $this->register());
        $this->assertNotSame($stored, $this->stored());
        $this->assertSame(4, DB::table('assets')->count());
    }

    public function test_a_sum_nothing_is_known_of_is_said_unknown_and_no_net_wealth_is_shown_that_cannot_be_worked_out(): void
    {
        [$zero, $unknown, $open, $overdrawn] = [$this->euros('0,00'), 'inconnu', 'aucune dette connue', 'aucun découvert connu'];
        $some = "Les variations chiffrées comparent les seuls éléments connus à chaque date ; une somme dont rien n'est connu à l'une des deux dates n'a ni montant, ni variation.";
        $noDebt = "Non calculé : aucune des dettes recensées n'a de valeur connue. Seul ce qui est possédé et connu est chiffré, dans le patrimoine brut.";
        $noAsset = "Non calculé : rien de ce qui est possédé n'a de valeur connue. Seules les dettes connues sont chiffrées.";
        $incoherent = 'son capital restant dû est incohérent : plus de capital remboursé que le montant dont le calcul part';

        // Carol's only loan: 6 000,00 on 10 January without interest, 500,00 a month from 10 February. Its lender said
        // nothing was left at the end of 1 February, and the first instalment was paid on the 10th all the same: more
        // repaid than observed, no value from then on. Her account is known: 9 999,99, then 9 499,99.
        $this->actingAs($this->carol);
        $loan = Loan::open($this->carolCourant, $this->terms(['name' => 'Prêt de Carol', 'principal_cents' => 600000, 'started_on' => '2026-01-10', 'rate_milli_percent' => 0, 'first_due_on' => '2026-02-10']));
        $loan->addObservation(CarbonImmutable::parse('2026-02-01'), 0);
        $loan->match($this->instalment($loan, 1), $this->line($this->carolCourant, '2026-02-10', -50000, 'Opr'));
        // Alice's car loan: 600,00 said to be left at the end of 1 May, and 1 000,00 repaid since — no value either.
        // The mortgage of the joint account keeps its 7 546,60.
        $this->actingAs($this->alice);
        $this->auto->addObservation(CarbonImmutable::parse('2026-05-01'), 60000);
        // Sacha, without household: an account whose balance is not known, and a loan of 10 000,00 nothing was paid of.
        $sacha = User::factory()->create(['name' => 'Sacha Seul']);
        $this->actingAs($sacha);
        Loan::open(Account::factory()->ownedBy($sacha)->opening(null, null)->create(['name' => 'Compte sans solde']), $this->terms(['name' => 'Prêt de Sacha']));
        [$register, $stored] = [$this->register(), $this->stored()];

        // The only debt is not known: what is owed has no figure — never 0,00 —, and neither has the net wealth, which
        // is not the 9 499,99 that are owned. What is owned is all known, and keeps its exact sum under its own name.
        $page = $this->page($this->carol)
            ->assertSeeInOrder(['Patrimoine incomplet.', "1 élément(s) de ce périmètre n'ont pas de valeur connue à cette date.", "Crédit « Prêt de Carol » : {$incoherent}.",
                "Une somme dont rien n'est connu n'est pas chiffrée : elle est dite inconnue, jamais 0,00 €.", 'Patrimoine net', $noDebt,
                '<h2>Ce qui est possédé</h2>', 'Comptes courants', $this->euros('9 499,99'), 'Courant Carol', 'Patrimoine brut', $this->euros('9 499,99'),
                '<h2>Ce qui est dû</h2>', 'Crédits', '<span class="unknown">inconnu</span>', 'Prêt de Carol', $incoherent, '<span class="unknown">inconnu</span>', 'Dettes', '<span class="unknown">inconnu</span>',
                '<h2>Actifs hors comptes bancaires</h2>'], false)
            ->assertDontSee('Découverts')->assertDontSee('il peut être à découvert')->assertDontSee('Aucune dette connue')->assertDontSee($noAsset, false);
        $this->assertSame([$this->euros('9 499,99'), $unknown, $unknown], $this->tiles($page));
        // Since the end of May nothing moved that is known; what is not known has neither a figure nor a change.
        $page->assertSeeInOrder([self::NOT_COMPARABLE, 'Le patrimoine au 31/05/2026 est incomplet : 1 élément(s) manquant(s).', 'Le patrimoine au 15/06/2026 est incomplet : 1 élément(s) manquant(s).', $some], false);
        $this->assertSame($this->table('31/05/2026', [
            [$this->euros('9 499,99'), $this->euros('9 499,99'), $zero],
            [$zero, $zero, $zero],
            [$this->euros('9 499,99'), $this->euros('9 499,99'), $zero],
            [$zero, $zero, $zero],
            [$unknown, $unknown, '—'],
            [$unknown, $unknown, '—'],
            [$unknown, $unknown, '—'],
        ]), $this->compared($page));
        // Against the end of January, when the loan was whole — 6 000,00, and 9 999,99 − 6 000,00 of net wealth.
        $page->set('reference', '2026-01-31')->assertSeeInOrder([self::NOT_COMPARABLE, 'Le patrimoine au 15/06/2026 est incomplet : 1 élément(s) manquant(s).', $some], false)->assertDontSee('Le patrimoine au 31/01/2026');
        $this->assertSame($this->table('31/01/2026', [
            [$this->euros('9 999,99'), $this->euros('9 499,99'), '-'.$this->euros('500,00')],
            [$zero, $zero, $zero],
            [$this->euros('9 999,99'), $this->euros('9 499,99'), '-'.$this->euros('500,00')],
            [$zero, $zero, $zero],
            [$this->euros('6 000,00'), $unknown, '—'],
            [$this->euros('6 000,00'), $unknown, '—'],
            [$this->euros('3 999,99'), $unknown, '—'],
        ]), $this->compared($page));
        // Month after month: a figure while the loan is known, then none — and no column is drawn for what is no figure.
        $page->assertSeeInOrder(['<title>Patrimoine net au 30/11/2025 : inconnu</title>', '<title>Patrimoine net au 31/12/2025 : '.$this->euros('9 999,99').'</title>', '<title>Patrimoine net au 31/01/2026 : '.$this->euros('3 999,99').'</title>',
            '<title>Patrimoine net au 28/02/2026 : inconnu</title>', '<title>Patrimoine net au 15/06/2026 : inconnu</title>', '</svg>',
            "Sans colonne : le patrimoine net de cette date est inconnu — il n'est ni nul, ni chiffré.",
            '30/11/2025', $unknown, $open, $unknown,
            '31/12/2025', $this->euros('9 999,99'), $zero, $this->euros('9 999,99'),
            '31/01/2026', $this->euros('9 999,99'), $this->euros('6 000,00'), $this->euros('3 999,99'),
            '28/02/2026', $this->euros('9 499,99'), $unknown, $unknown,
            '15/06/2026', $this->euros('9 499,99'), $unknown, $unknown,
            'Patrimoine à la fin de chaque année', '31/12/2025', $this->euros('9 999,99'), $zero, $this->euros('9 999,99'), '15/06/2026', $this->euros('9 499,99'), $unknown, $unknown], false)
            ->assertDontSee('Patrimoine incomplet à cette date');
        // Thirteen points, eleven of which are no figure: two columns.
        $chart = Str::betweenFirst($page->html(), 'aria-label="Patrimoine net à la fin de chaque mois"', '</svg>');
        $this->assertSame([13, 11, 2], [substr_count($chart, '<title>'), substr_count($chart, ' : inconnu</title>'), substr_count($chart, '<path class="col')]);
        // The home page gives no figure either, and says why.
        $home = $this->home($this->carol)->assertSeeInOrder(['Patrimoine net au 15/06/2026', 'Incomplet : 1 élément(s) sans valeur connue, qui ne sont pas comptés pour zéro.', $noDebt], false);
        $this->assertSame($unknown, $this->tile($home, 'Patrimoine net au 15/06/2026'));
        $this->assertStringNotContainsString('€', Str::before(Str::after($home->html(), 'Patrimoine net au 15/06/2026'), '</div>'));

        // One debt of two is not known, among everything Alice sees: what is owed keeps the sum of what is known —
        // 7 546,60 —, said incomplete, and so does the net wealth: 272 906,79 − 7 546,60. Everything owned is known:
        // its sum is exact, and is not said incomplete.
        $page = $this->page($this->alice)
            ->assertSeeInOrder(['<h2>Ce qui est dû</h2>', 'Crédits', $this->euros('7 546,60'), 'incomplet', 'Prêt immobilier commun', $this->euros('7 546,60'), 'Prêt auto', $incoherent, '<span class="unknown">inconnu</span>',
                'Dettes', $this->euros('7 546,60'), 'incomplet', '<h2>Actifs hors comptes bancaires</h2>'], false)
            ->assertDontSee('Non calculé')->assertDontSee('Découverts');
        $this->assertSame([$this->euros('272 906,79'), $this->euros('7 546,60').' incomplet', $this->euros('265 360,19').' incomplet'], $this->tiles($page));
        $home = $this->home($this->alice)->assertSee('Incomplet : 1 élément(s) sans valeur connue, qui ne sont pas comptés pour zéro.')->assertDontSee('Non calculé');
        $this->assertSame($this->euros('265 360,19').' incomplet', $this->tile($home, 'Patrimoine net au 15/06/2026'));
        // Of what is private to her, that loan is the only debt: 1 700,00 + 5 175,00 + 10 600,00 owned, and nothing else is a figure.
        $page = $this->page($this->alice, ['perimetre' => 'private'])->assertSee($noDebt, false);
        $this->assertSame([$this->euros('17 475,00'), $unknown, $unknown], $this->tiles($page));
        // What is common to her household holds nothing of it: complete, to the cent.
        $page = $this->page($this->alice, ['perimetre' => 'common'])->assertDontSee('Patrimoine incomplet.')->assertDontSee('Non calculé');
        $this->assertSame([$this->euros('255 431,79'), $this->euros('7 546,60'), $this->euros('247 885,19')], $this->tiles($page));

        // Nothing owned is known, and a debt is: what is owned has no figure, and neither has the net wealth — which is
        // not − 10 000,00. The loan keeps its figure; the debts are said incomplete, for the account may be overdrawn.
        $page = $this->page($sacha)
            ->assertSeeInOrder(['Patrimoine incomplet.', 'Compte « Compte sans solde » : aucun solde initial n’est renseigné : son solde n’est pas connu.',
                'il peut être à découvert : les dettes ne sont alors jamais dites complètes.', 'Patrimoine net', $noAsset,
                '<h2>Ce qui est possédé</h2>', 'Comptes courants', '<span class="unknown">inconnu</span>', 'Compte sans solde', 'aucun solde initial n’est renseigné : son solde n’est pas connu', '<span class="unknown">inconnu</span>',
                'Patrimoine brut', '<span class="unknown">inconnu</span>',
                '<h2>Ce qui est dû</h2>', 'Découverts', $overdrawn, 'Crédits', $this->euros('10 000,00'), 'Prêt de Sacha', $this->euros('10 000,00'), 'Dettes', $this->euros('10 000,00'), 'incomplet',
                '<h2>Actifs hors comptes bancaires</h2>'], false)
            ->assertDontSee($noDebt, false)->assertDontSee('-'.$this->euros('10 000,00'));
        $this->assertSame([$unknown, $this->euros('10 000,00').' incomplet', $unknown], $this->tiles($page));
        $this->assertSame($this->table('31/05/2026', [
            [$unknown, $unknown, '—'],
            [$zero, $zero, $zero],
            [$unknown, $unknown, '—'],
            [$overdrawn, $overdrawn, '—'],
            [$this->euros('10 000,00'), $this->euros('10 000,00'), $zero],
            [$this->euros('10 000,00').' incomplet', $this->euros('10 000,00').' incomplet', $zero],
            [$unknown, $unknown, '—'],
        ]), $this->compared($page));
        $home = $this->home($sacha)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $noAsset], false);
        $this->assertSame($unknown, $this->tile($home, 'Patrimoine net au 15/06/2026'));

        // Reading wrote nothing.
        $this->assertSame([$register, $stored], [$this->register(), $this->stored()]);
    }

    public function test_the_savings_accounts_of_the_perimeter_are_told_apart(): void
    {
        // Alice's savings account: 5 000,00 at the end of 2025; 75,00 of interest, 300,00 moved in, 200,00 taken out — 5 175,00.
        $this->page($this->alice)
            ->assertSeeInOrder(['<h2>Épargne</h2>', 'déjà comptés plus haut dans la classe « Épargne » : rien n\'est ajouté ici.', "Un virement vers l'épargne reste un virement — ni une dépense, ni un revenu.",
                "Compte d'épargne", 'Solde au 15/06/2026', 'Livret Alice', $this->euros('5 175,00'), "Total de l'épargne", $this->euros('5 175,00'),
                "Mouvements de l'épargne du 01/01/2026 au 15/06/2026", 'Versements', 'Retraits', 'Intérêts réellement perçus', 'Ajustements', 'Variation du solde',
                'Livret Alice', $this->euros('300,00'), '-'.$this->euros('200,00'), $this->euros('75,00'), $this->euros('0,00'), '+'.$this->euros('175,00'),
                'Total', $this->euros('300,00'), '-'.$this->euros('200,00'), $this->euros('75,00'), $this->euros('0,00'), '+'.$this->euros('175,00'),
                // The year before: nothing moved that is known, and the balance at its start is not known.
                "Mouvements de l'épargne du 01/01/2025 au 31/12/2025", 'Livret Alice', $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'), $this->euros('0,00'), 'inconnue',
                'Versements + retraits + intérêts + ajustements = variation du solde', 'aucun taux n\'est calculé',
                'Épargne à la fin de chaque mois', 'aria-label="'.e("Total de l'épargne à la fin de chaque mois").'"', '<title>Épargne au 30/06/2025 : inconnue</title>', '<title>Épargne au 31/03/2026 : '.$this->euros('5 375,00').'</title>',
                'Voir les chiffres', '30/11/2025', 'inconnu', '31/12/2025', $this->euros('5 000,00'), '31/01/2026', $this->euros('5 075,00'), '28/02/2026', $this->euros('5 075,00'),
                '31/03/2026', $this->euros('5 375,00'), '30/04/2026', $this->euros('5 375,00'), '31/05/2026', $this->euros('5 175,00'), '15/06/2026', $this->euros('5 175,00')], false);

        // On a day of March, before the withdrawal: 5 375,00, of which 300,00 moved in and 75,00 of interest since 1 January.
        $this->page($this->alice, ['perimetre' => 'private', 'date' => '2026-03-31'])
            ->assertSeeInOrder(['Solde au 31/03/2026', 'Livret Alice', $this->euros('5 375,00'), "Mouvements de l'épargne du 01/01/2026 au 31/03/2026", 'Livret Alice', $this->euros('300,00'), $this->euros('0,00'), $this->euros('75,00'), $this->euros('0,00'), '+'.$this->euros('375,00')], false);

        // No savings account is common to the household, and Bob has none: the section says so, and nothing of Alice's is there.
        foreach ([$this->page($this->alice, ['perimetre' => 'common']), $this->page($this->bob), $this->page($this->bob, ['perimetre' => 'private']), $this->page($this->carol)] as $page) {
            $page->assertSeeInOrder(['<h2>Épargne</h2>', "Aucun compte d'épargne dans ce périmètre. Un compte d'épargne se crée dans"], false)
                ->assertDontSee('Livret Alice')->assertDontSee("Total de l'épargne", false)->assertDontSee($this->euros('5 175,00'))->assertDontSee('Intérêts réellement perçus');
        }
    }

    public function test_the_home_page_shows_the_net_wealth_of_everything_the_reader_sees(): void
    {
        // Whatever the period and the accounts ticked: a state of today, of everything Alice sees.
        $tile = ["Où va l'argent", 'Capital restant dû', 'Patrimoine net au 15/06/2026', $this->euros('261 810,19'), "Ce qui est possédé moins ce qui est dû aujourd'hui, sur tout ce que vous voyez — quels que soient la période et les comptes cochés.",
            '<a href="'.route('wealth').'">Patrimoine</a>'];
        foreach ([[], ['periode' => 'last-year'], ['periode' => 'last-month', 'comptes' => $this->livret->id], ['comptes' => $this->joint->id]] as $query) {
            $this->home($this->alice, $query)->assertSeeInOrder($tile, false)->assertDontSee('Incomplet :');
        }
        // The other figures of the home page are what they were: the flows of June, the liquidity, what is left to repay.
        $before = $this->home($this->alice)
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('500,00'), 'Solde des flux', '-'.$this->euros('500,00'), 'Liquidités disponibles au 15/06/2026', $this->euros('2 131,79'), 'Capital restant dû', $this->euros('11 096,60')]);
        // Everything but the tile of the net wealth, which closes on its link.
        $figures = fn (string $html): string => trim(preg_replace('/\s+/u', ' ', strip_tags(Str::before($html, 'Patrimoine net au').Str::after($html, 'Patrimoine</a>'))));

        // A valuation moves the wealth — 400,00 more for the portfolio — and nothing else on the page.
        $this->pea->addValuation(CarbonImmutable::parse('2026-06-10'), 1100000);
        $after = $this->home($this->alice)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('262 210,19')])->assertDontSee($this->euros('261 810,19'));
        $this->assertSame($figures($before->html()), $figures($after->html()));
        $this->assertStringContainsString('Liquidités disponibles au 15/06/2026', $figures($after->html()));

        // Each reader has theirs: Bob 1 234,56 + 7 777,77 + 431,79 + 255 000,00 − 7 546,60; Carol her account alone.
        $this->home($this->bob)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('256 897,52')])->assertDontSee($this->euros('262 210,19'));
        $this->home($this->carol)->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('9 999,99')])->assertDontSee($this->euros('256 897,52'));
        $this->actingAs($this->alice)->get('/')->assertOk()->assertSeeInOrder(['Patrimoine net au 15/06/2026', $this->euros('262 210,19')]);
    }
}
