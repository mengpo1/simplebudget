<?php

namespace Tests\Feature\Imports;

use App\Livewire\Dashboard;
use App\Livewire\ImportPage;
use App\Livewire\Imports;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The journey of an import (UX-06, DESIGN.md §4.4): the settings of the last import a person confirmed
 * on an account read the next statement of that account — never the settings of anybody else, of
 * another account, of a draft or of an import cancelled since —; the categories the rules would give
 * the lines to create are told before confirming, and nothing is written or learned before; the lines
 * to decide are apart; an interrupted import is found again from the home page. Synthetic statements only.
 */
class ImportJourneyTest extends TestCase
{
    use ReadsImportPages, RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    /** A bank that writes two columns, debits positive, and no thousands separator: nothing a file shows alone. */
    private const HEADER = 'Date opération;Libellé;Débit;Crédit';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileUploadConfiguration::disk());
        $this->travelTo('2026-12-07 10:00');

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $lines  day, label, debit, credit
     */
    private static function csv(array $lines, string $header = self::HEADER): string
    {
        return implode("\r\n", [$header, ...array_map(fn (array $line) => implode(';', $line), $lines)])."\r\n";
    }

    private function send(User $user, Account $account, string $name, string $content): Testable
    {
        return Livewire::actingAs($user)->test(Imports::class)->set('account', $account->id)
            ->set('files', [UploadedFile::fake()->createWithContent($name, $content)])->call('receive');
    }

    private function draft(string $name): Import
    {
        return Import::withoutGlobalScope(VisibleToCurrentUser::class)->where('filename', $name)->sole();
    }

    private function page(User $user, string $name): Testable
    {
        return Livewire::actingAs($user)->test(ImportPage::class, ['id' => $this->draft($name)->id]);
    }

    /** Reads a statement on step 2 the way of the bank above, and confirms it. */
    private function first(User $user, Account $account, string $name, string $content, string $saveAs = ''): Testable
    {
        $this->send($user, $account, $name, $content);
        $page = $this->page($user, $name)->assertSee('Étape 2 sur 4')
            ->set('settings.date_column', 'Date opération')->set('settings.date_format', 'd/m/Y')->set('settings.label_column', 'Libellé')
            ->set('settings.amounts', 'two')->set('settings.debit_column', 'Débit')->set('settings.credit_column', 'Crédit')->set('settings.debit_sign', 'positive')
            ->set('settings.decimal_separator', ',')->set('settings.thousands_separator', 'none');
        if ($saveAs !== '') {
            $page->set('saveProfile', true)->set('profileName', $saveAs);
        }

        return $page->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors();
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    public function test_the_next_statement_of_an_account_is_read_with_the_settings_of_the_last_import_confirmed_there(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', ''], ['05/11/2026', 'VIR SALAIRE', '', '2500,00']]), 'Banque Exemple');
        $profile = DB::table('import_profiles')->sole();
        $settings = $this->draft('novembre.csv')->settings;

        // One gesture after the file: the statement is read at once, as before, and nothing is written yet.
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['01/12/2026', 'PRLV LOYER', '700,00', ''], ['04/12/2026', 'CB LIBRAIRIE', '23,50', '']]))
            ->assertRedirect(route('imports.show', ['id' => $this->draft('decembre.csv')->id]));
        $this->assertSame([$settings, 'Banque Exemple'], [$this->draft('decembre.csv')->settings, $this->draft('decembre.csv')->profile_name]);
        $this->assertSame(2, DB::table('transactions')->count());
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 3 sur 4')
            ->assertSee('Fichier lu avec les réglages de votre import confirmé le 07/12/2026 sur ce compte (« novembre.csv »).', false)
            ->assertSee('Modifier la lecture du fichier');
        $this->assertStringContainsString('En confirmant À créer 2 ', self::pageText($page));

        // Every setting stays open to change: back to step 2, the same settings are there, said to come from that import.
        $page->call('remap')->assertSee('Étape 2 sur 4')->assertSet('settings.debit_sign', 'positive')->assertSet('settings.thousands_separator', 'none');
        $this->assertStringContainsString('Réglages repris de votre import confirmé le 07/12/2026 sur ce compte (« novembre.csv »). Vérifiez-les : tous restent modifiables.', self::pageText($page));
        $page->set('settings.label_column_2', 'Débit')->assertDontSee('Réglages repris de votre import'); // said only while the settings are those
        $this->travel(1)->seconds(); // confirmed after November's, to the second: the last one is December's
        $page->set('settings.label_column_2', '')->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors();
        $this->assertSame(4, DB::table('transactions')->count());

        // The saved profile was never written by any of this.
        $this->assertEquals($profile, DB::table('import_profiles')->sole());

        // A file the settings do not read at once opens step 2 with them, and with the profile that still says them.
        $this->send($this->alice, $this->courant, 'contraire.csv', self::csv([['05/12/2026', 'VIR SALAIRE', '', '2.500,00']]));
        $this->page($this->alice, 'contraire.csv')->assertSee('Étape 2 sur 4')->assertSet('profileId', (string) $profile->id)->assertSet('profileName', 'Banque Exemple')
            ->set('settings.thousands_separator', '.')->call('preview')->assertHasNoErrors()->call('remap')->assertSet('profileId', '');
        // Read with a separator the profile does not say, the file was not read with that profile: its name is not kept.
        $this->assertNull($this->draft('contraire.csv')->profile_name);

        // Once the profile says something else, its name no longer goes with these settings: neither when reading at once, nor at step 2.
        DB::table('import_profiles')->update(['settings' => json_encode(['thousands_separator' => '.'] + json_decode($profile->settings, true))]);
        $this->send($this->alice, $this->courant, 'janvier.csv', self::csv([['02/12/2026', 'CB KIOSQUE', '4,00', '']]));
        $this->assertSame([$settings, null], [$this->draft('janvier.csv')->settings, $this->draft('janvier.csv')->profile_name]);
        $this->page($this->alice, 'janvier.csv')->assertSee('Fichier lu avec les réglages de votre import confirmé le 07/12/2026 sur ce compte (« decembre.csv »).', false)
            ->call('remap')->assertSet('profileId', '');
    }

    public function test_settings_are_never_taken_from_somebody_else_another_account_a_draft_or_a_cancelled_import(): void
    {
        $statement = self::csv([['03/11/2026', 'PRLV ASSURANCE', '45,00', '']]);
        // Bob confirms an import of the joint account they share; Alice confirms one of her own account.
        $this->first($this->bob, $this->joint, 'bob-joint.csv', $statement);
        $this->first($this->alice, $this->courant, 'alice-courant.csv', $statement);

        // Neither reads Alice's statement of the joint account: step 2, from what the file suggests alone.
        $this->send($this->alice, $this->joint, 'alice-joint.csv', $statement)->assertRedirect(route('imports.show', ['id' => $this->draft('alice-joint.csv')->id]));
        $this->assertNull($this->draft('alice-joint.csv')->previewed_at);
        $this->page($this->alice, 'alice-joint.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.debit_sign', '')
            ->assertDontSee('Réglages repris de votre import') // nothing of Bob's import, nor of another account
            ->assertDontSee('bob-joint.csv'); // the name of Bob's file is not told either

        // A draft is not a reading to start from, read or not, even confirmed later by another person.
        $draft = $this->send($this->alice, $this->livret, 'livret-brouillon.csv', $statement);
        $this->page($this->alice, 'livret-brouillon.csv')
            ->set('settings.date_column', 'Date opération')->set('settings.date_format', 'd/m/Y')->set('settings.label_column', 'Libellé')
            ->set('settings.amounts', 'two')->set('settings.debit_column', 'Débit')->set('settings.credit_column', 'Crédit')->set('settings.debit_sign', 'positive')
            ->set('settings.decimal_separator', ',')->set('settings.thousands_separator', 'none')->call('preview')->assertHasNoErrors();
        $this->send($this->alice, $this->livret, 'livret-suivant.csv', $statement);
        $this->assertNull($this->draft('livret-suivant.csv')->previewed_at);

        // An import cancelled since is not one either: its settings may be why it was cancelled.
        $this->page($this->alice, 'livret-brouillon.csv')->call('confirm')->assertHasNoErrors()->call('cancel')->assertHasNoErrors();
        $this->assertSame('cancelled', $this->draft('livret-brouillon.csv')->status);
        $this->send($this->alice, $this->livret, 'livret-apres-annulation.csv', $statement);
        $this->assertNull($this->draft('livret-apres-annulation.csv')->previewed_at);
        $this->page($this->alice, 'livret-apres-annulation.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.debit_sign', '');

        // Bob's next statement of the joint account is read with his own settings, and with nobody else's.
        $this->send($this->bob, $this->joint, 'bob-joint-2.csv', $statement);
        $this->assertNotNull($this->draft('bob-joint-2.csv')->previewed_at);
        $this->page($this->bob, 'bob-joint-2.csv')->assertSee('Fichier lu avec les réglages de votre import confirmé le 07/12/2026 sur ce compte (« bob-joint.csv »).', false);
    }

    public function test_a_file_that_contradicts_the_settings_is_not_read_and_nothing_is_put_in_their_place(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', '']]));

        // The bank now writes its thousands with a dot: the file says so without doubt, against the settings.
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['01/12/2026', 'PRLV LOYER', '700,00', ''], ['05/12/2026', 'VIR SALAIRE', '', '2.500,00']]));
        $this->assertNull($this->draft('decembre.csv')->previewed_at);
        $this->assertSame(0, DB::table('import_rows')->where('import_id', $this->draft('decembre.csv')->id)->count());
        // Step 2: the settings as they were, the separator of the file said next to them, and not put in their place.
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.thousands_separator', 'none')
            ->assertSee('et non celui indiqué ci-dessus');
        $this->assertStringContainsString('Réglages repris de votre import confirmé le 07/12/2026 sur ce compte (« novembre.csv »)', self::pageText($page));

        // A file that cannot be read so — a column renamed — is not read either: step 2, the settings as they were.
        $this->send($this->alice, $this->courant, 'janvier.csv', self::csv([['01/12/2026', 'PRLV LOYER', '700,00', '']], 'Date;Libellé;Débit;Crédit'));
        $this->assertNull($this->draft('janvier.csv')->previewed_at);
        $this->page($this->alice, 'janvier.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.date_column', 'Date opération')
            ->call('preview')->assertHasErrors('settings');
        $this->assertSame(1, DB::table('transactions')->count());
    }

    public function test_two_imports_confirmed_in_the_same_second_with_other_settings_leave_none_to_start_from(): void
    {
        $statement = self::csv([['03/11/2026', 'PRLV LOYER', '700,00', '']]);
        $this->first($this->alice, $this->courant, 'a.csv', $statement);
        // Within the same second (the time is kept to the second), another reading is confirmed.
        $this->send($this->alice, $this->courant, 'b.csv', $statement);
        $this->page($this->alice, 'b.csv')->call('remap')->set('settings.thousands_separator', '.')
            ->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors();

        // Neither is the last one: the next statement is not read, and step 2 starts from the file alone.
        $this->send($this->alice, $this->courant, 'c.csv', $statement);
        $this->assertNull($this->draft('c.csv')->previewed_at);
        $this->page($this->alice, 'c.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.debit_sign', '')->assertDontSee('Réglages repris de votre import');

        // A second later, the last one is told apart again.
        $this->travel(1)->seconds();
        $this->page($this->alice, 'c.csv')->set('settings.date_column', 'Date opération')->set('settings.date_format', 'd/m/Y')->set('settings.label_column', 'Libellé')
            ->set('settings.amounts', 'two')->set('settings.debit_column', 'Débit')->set('settings.credit_column', 'Crédit')->set('settings.debit_sign', 'positive')
            ->set('settings.decimal_separator', ',')->set('settings.thousands_separator', 'none')->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors();
        $this->send($this->alice, $this->courant, 'd.csv', $statement);
        $this->assertSame($this->draft('c.csv')->settings, $this->draft('d.csv')->settings);
    }

    public function test_a_file_written_with_another_decimal_separator_is_not_read_and_the_separator_it_shows_is_told(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', '']]));

        // The bank now writes 23.50: read with a comma, 23.50 would be no amount, or another one; the file is not read.
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['01/12/2026', 'CB LIBRAIRIE', '23.50', '']]));
        $this->assertNull($this->draft('decembre.csv')->previewed_at);
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 2 sur 4')->assertSet('settings.decimal_separator', ',');
        $this->assertStringContainsString('D\'après les montants de ce fichier, le séparateur décimal est « Point (12.50) », et non celui indiqué ci-dessus. Vérifiez ce réglage : il n\'est pas modifié à votre place.', self::pageText($page));
        // Said, never put in place of the setting; said no more once the setting is that of the file.
        $page->assertSeeHtml('wire:model.live="settings.decimal_separator"') // told again as soon as the setting changes
            ->set('settings.decimal_separator', '.')->assertDontSee('le séparateur décimal est', false)
            ->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors()->assertDontSee('Les règles de catégorisation ont changé', false);
        $this->assertNull($page->viewData('rows')); // without a notice, the lines stay folded
        $this->assertSame(-2350, Transaction::query()->where('label', 'CB LIBRAIRIE')->sole()->amount_cents);
    }

    public function test_the_counts_shown_before_confirming_are_those_written_by_confirming(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', ''], ['05/11/2026', 'CB CINEMA', '9,50', '']]));
        // The cinema line is deleted since: a later statement that carries it again does not bring it back unless asked.
        $this->actingAs($this->alice);
        Transaction::query()->where('label', 'CB CINEMA')->sole()->delete();

        // Six lines: the rent again (in the register), the cinema (deleted before), two new ones, one set aside by choice,
        // and a debit written negative against the settings (invalid). Worked out by hand from these lines:
        // to create 2 — in 2 500,00 €, out -23,50 €; matched 1; ignored 2 (1 deleted before); invalid 1.
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([
            ['03/11/2026', 'PRLV LOYER', '700,00', ''], ['05/11/2026', 'CB CINEMA', '9,50', ''], ['01/12/2026', 'CB LIBRAIRIE', '23,50', ''],
            ['02/12/2026', 'VIR SALAIRE', '', '2500,00'], ['03/12/2026', 'CB KIOSQUE', '4,00', ''], ['04/12/2026', 'CB BOULANGERIE', '-3,10', ''],
        ]));
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 3 sur 4')->call('showAllLines');
        $kiosk = DB::table('import_rows')->where('import_id', $this->draft('decembre.csv')->id)->where('label', 'CB KIOSQUE')->value('position');
        $page->call('decide', $kiosk, 'skip');
        $text = self::pageText($page);
        foreach ([' À créer 2 2 500,00 € en entrées · -23,50 € en sorties ', ' Déjà dans le registre, à rapprocher 1 ', ' Doublons certains 0 ',
            ' À ignorer 2 dont 1 supprimée(s) précédemment ', ' Invalides 1 '] as $tile) {
            $this->assertStringContainsString($tile, $text);
        }

        // Asked, the cinema comes back: it is then one to create, and no more one of the lines set aside that were deleted before.
        $cinema = DB::table('import_rows')->where('import_id', $this->draft('decembre.csv')->id)->where('label', 'CB CINEMA')->value('position');
        $page->call('decide', $cinema, 'create');
        $text = self::pageText($page);
        $this->assertStringContainsString(' À créer 3 2 500,00 € en entrées · -33,00 € en sorties ', $text);
        $this->assertStringContainsString(' À ignorer 1 par choix ', $text);

        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();
        $outcomes = DB::table('import_rows')->where('import_id', $this->draft('decembre.csv')->id)->orderBy('position')->pluck('outcome')->all();
        $this->assertSame(['matched', 'created', 'created', 'created', 'skipped', 'invalid'], $outcomes);
        $written = DB::table('transactions')->whereNull('deleted_at')->where('booked_on', '>=', '2026-11-05')->orderBy('booked_on')->pluck('amount_cents')->all();
        $this->assertSame([-950, -2350, 250000], $written);
        $text = self::pageText($page);
        foreach ([' Créées 3 2 500,00 € en entrées · -33,00 € en sorties ', ' Rapprochées 1 ', ' Ignorées 1 par choix ', ' Invalides 1 '] as $tile) {
            $this->assertStringContainsString($tile, $text);
        }
    }

    public function test_the_categories_the_rules_would_give_are_told_before_confirming_and_nothing_is_learned_before(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([
            ['03/11/2026', 'CB CAFE DE LA GARE', '1,20', ''], ['04/11/2026', 'CB SUPERMARCHE DUPONT', '45,90', ''],
        ]));
        // Alice chose a category for the café by hand.
        Transaction::query()->where('amount_cents', -120)->sole()->categorise($this->common('food.restaurants'));
        $before = [DB::table('transactions')->count(), DB::table('transaction_versions')->count(), DB::table('transactions')->where('category_source', 'manual')->count()];

        // The next statement: the café again (learned), the supermarket again (found: not created), electricity (dictionary), a bookshop (none).
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([
            ['01/12/2026', 'CB CAFE DE LA GARE', '1,30', ''], ['04/11/2026', 'CB SUPERMARCHE DUPONT', '45,90', ''],
            ['02/12/2026', 'PRLV ELECTRICITE', '61,37', ''], ['03/12/2026', 'CB LIBRAIRIE DU PORT', '23,50', ''],
        ]));
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 3 sur 4');
        $this->assertStringContainsString('Catégories prévues des 3 opération(s) à créer : 1 d\'après vos choix, 1 d\'après le dictionnaire, 1 à catégoriser.', self::pageText($page));
        $page->call('showAllLines');
        $text = self::pageText($page);
        $this->assertStringContainsString('CB CAFE DE LA GARE -1,30 € Nouvelle '.$this->common('food.restaurants')->path().' (auto, d’après vos choix, prévue)', $text);
        $this->assertStringContainsString('PRLV ELECTRICITE -61,37 € Nouvelle '.$this->common('housing.energy')->path().' (auto, dictionnaire, prévue)', $text);
        $this->assertStringContainsString('CB LIBRAIRIE DU PORT -23,50 € Nouvelle À catégoriser', $text);
        // The line found in the register is not one to create: no category is proposed for it, and it is not touched.
        $this->assertStringContainsString('CB SUPERMARCHE DUPONT -45,90 € Déjà présente (probable)', $text);
        $this->assertStringNotContainsString('CB SUPERMARCHE DUPONT -45,90 € Déjà présente (probable) ↔ 04/11/2026 · CB SUPERMARCHE DUPONT · -45,90 € '.$this->common('food.groceries')->path(), $text);
        // Nothing written, nothing learned, before confirming.
        $this->assertSame($before, [DB::table('transactions')->count(), DB::table('transaction_versions')->count(), DB::table('transactions')->where('category_source', 'manual')->count()]);

        // Confirmed: the categories given are those announced.
        $page->call('confirm')->assertHasNoErrors()->assertSee('Import confirmé.')->assertDontSee('Les règles de catégorisation ont changé', false); // no false alarm
        $given = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->whereIn('transactions.label', ['CB CAFE DE LA GARE', 'PRLV ELECTRICITE', 'CB LIBRAIRIE DU PORT'])->where('transactions.booked_on', '>=', '2026-12-01')
            ->orderBy('transactions.booked_on')->get(['categories.code', 'transactions.category_source'])->map(fn (object $line) => [$line->code, $line->category_source])->all();
        $this->assertSame([['food.restaurants', 'learned'], ['housing.energy', 'dictionary'], [null, null]], $given);
        $this->assertStringContainsString('CB LIBRAIRIE DU PORT -23,50 € Nouvelle À catégoriser Créée', self::pageText($page));
    }

    public function test_a_category_shown_before_rules_changed_is_not_presented_as_the_one_given(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'CB LIBRAIRIE DU PORT', '18,00', '']]));
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['03/12/2026', 'CB LIBRAIRIE DU PORT', '23,50', '']]));
        $page = $this->page($this->alice, 'decembre.csv')->call('showAllLines');
        $this->assertStringContainsString('CB LIBRAIRIE DU PORT -23,50 € Nouvelle À catégoriser', self::pageText($page));

        // Meanwhile, in another window, Alice classes the November line by hand: the rules now give the December one that category.
        $this->actingAs($this->alice);
        Transaction::query()->where('amount_cents', -1800)->sole()->categorise($this->common('leisure.outings'));

        // Confirming applies the rules of its moment, and says the categories shown are no longer those given.
        $page->call('confirm')->assertHasNoErrors()
            ->assertSee('Les règles de catégorisation ont changé depuis l’affichage de la vérification', false);
        $this->assertSame($this->common('leisure.outings')->id, Transaction::query()->where('amount_cents', -2350)->sole()->category_id);
        $this->assertStringContainsString('CB LIBRAIRIE DU PORT -23,50 € Nouvelle '.$this->common('leisure.outings')->path().' Créée', self::pageText($page));

        // A category shown, then archived before confirming: the line is created without it, and that is said too.
        // The lines were not opened before confirming: the notice opens them, to show the category each line received.
        $this->send($this->alice, $this->courant, 'janvier.csv', self::csv([['05/12/2026', 'CB LIBRAIRIE DU PORT', '9,90', '']]));
        $page = $this->page($this->alice, 'janvier.csv');
        $this->assertStringContainsString('Catégories prévues des 1 opération(s) à créer : 1 d\'après vos choix, 0 d\'après le dictionnaire, 0 à catégoriser.', self::pageText($page));
        $this->assertNull($page->viewData('rows'));
        DB::table('categories')->where('id', $this->common('leisure.outings')->id)->update(['archived_at' => now()]);
        $page->call('confirm')->assertHasNoErrors()->assertSee('Les règles de catégorisation ont changé depuis l’affichage de la vérification', false);
        $this->assertNull(Transaction::query()->where('amount_cents', -990)->sole()->category_id);
        $this->assertNotNull($page->viewData('rows'));
        $this->assertStringContainsString('CB LIBRAIRIE DU PORT -9,90 € Nouvelle À catégoriser Créée', self::pageText($page));
    }

    public function test_what_was_learned_on_a_private_account_is_not_proposed_for_the_joint_account(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'CB CAFE DE LA GARE', '1,20', '']]));
        Transaction::query()->where('amount_cents', -120)->sole()->categorise($this->common('food.restaurants'));

        $this->first($this->alice, $this->joint, 'joint-novembre.csv', self::csv([['04/11/2026', 'CB SUPERMARCHE DUPONT', '45,90', '']]));
        $this->send($this->alice, $this->joint, 'joint-decembre.csv', self::csv([['01/12/2026', 'CB CAFE DE LA GARE', '1,30', '']]));
        $page = $this->page($this->alice, 'joint-decembre.csv')->assertSee('Étape 3 sur 4');
        $this->assertStringContainsString('Catégories prévues des 1 opération(s) à créer : 0 d\'après vos choix, 0 d\'après le dictionnaire, 1 à catégoriser.', self::pageText($page));
        $this->assertStringContainsString('CB CAFE DE LA GARE -1,30 € Nouvelle À catégoriser', self::pageText($page->call('showAllLines')));
    }

    public function test_the_lines_to_decide_are_apart_and_one_decision_each_is_required(): void
    {
        // Two operations entered by hand, alike, that one line of the statement may be either of.
        $this->actingAs($this->alice);
        Transaction::factory()->on($this->courant)->create(['amount_cents' => -1500, 'booked_on' => '2026-12-01', 'label' => 'Boulangerie']);
        Transaction::factory()->on($this->courant)->create(['amount_cents' => -1500, 'booked_on' => '2026-12-02', 'label' => 'Pâtisserie']);
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', '']]));
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['03/12/2026', 'CB BOULANGERIE', '15,00', ''], ['04/12/2026', 'PRLV LOYER', '700,00', '']]));

        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Lignes à trancher (1)');
        $this->assertStringContainsString('À trancher 1 une décision par ligne', self::pageText($page));
        // The line is there without listing the statement; nothing can be confirmed before it is decided.
        $this->assertNull($page->viewData('rows'));
        $page->assertSeeHtml('aria-label="Décision pour la ligne 1"')->assertSee('C\'est : 01/12/2026 · Boulangerie', false)
            ->call('confirm')->assertHasErrors('import');
        $choice = Transaction::query()->where('label', 'Boulangerie')->value('id');
        $page->call('decide', 1, 'match:'.$choice)->assertHasNoErrors()->assertSee('Lignes à trancher (1)'); // the line stays apart, its decision shown, to be changed if need be
        $this->assertStringContainsString('À trancher 0 aucune ligne', self::pageText($page));
        $page->call('confirm')->assertHasNoErrors();
        $this->assertSame($choice, DB::table('import_rows')->where('import_id', $this->draft('decembre.csv')->id)->where('position', 1)->value('transaction_id'));
    }

    public function test_an_interrupted_import_is_found_again_from_the_home_page_by_its_author_alone(): void
    {
        $this->first($this->alice, $this->courant, 'novembre.csv', self::csv([['03/11/2026', 'PRLV LOYER', '700,00', ''], ['04/11/2026', 'CB LIBRAIRIE', '23,50', '']]));
        $this->send($this->alice, $this->courant, 'decembre.csv', self::csv([['03/12/2026', 'CB LIBRAIRIE', '23,50', ''], ['04/12/2026', 'PRLV LOYER', '700,00', '']]));
        $this->page($this->alice, 'decembre.csv')->call('decide', 1, 'skip')->assertHasNoErrors();

        // The home page counts it and leads to the list, where it comes first, with where it stands and when it goes.
        Livewire::actingAs($this->alice)->test(Dashboard::class)
            ->assertSeeHtml('href="'.route('imports').'#a-terminer"')->assertSeeHtml('<span class="count hot">1</span>Imports à terminer</a>');
        $list = Livewire::actingAs($this->alice)->test(Imports::class)->assertSeeHtml('id="a-terminer"');
        $this->assertStringContainsString('Où il en estEffacé leActions 07/12/2026 10:00 Courant Alice decembre.csv Prévisualisation à confirmer · réglages enregistrés · 1 décision(s) conservée(s) 14/12/2026 Reprendre', self::pageText($list));
        // Taken up again: the file, its settings and the decision kept; nothing confirmed on its own.
        $page = $this->page($this->alice, 'decembre.csv')->assertSee('Étape 3 sur 4');
        $this->assertEquals(['created' => 1, 'skipped' => 1], $page->viewData('summary')['outcomes']);
        $this->assertSame('draft', $this->draft('decembre.csv')->status);

        // Bob sees neither the draft nor its settings, nor any count of it.
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeHtml('<span class="count">0</span>Imports à terminer</a>');
        Livewire::actingAs($this->bob)->test(Imports::class)->assertDontSee('decembre.csv')->assertDontSeeHtml('id="a-terminer"');
        $this->actingAs($this->bob)->get(route('imports.show', ['id' => $this->draft('decembre.csv')->id]))->assertNotFound();
    }

    public function test_the_steps_are_shown_and_an_ofx_file_has_no_columns_to_state(): void
    {
        $page = Livewire::actingAs($this->alice)->test(Imports::class);
        $this->assertStringContainsString('Fichier : étape en cours Colonnes et réglages Vérification Rapport', self::pageText($page));

        $ofx = "OFXHEADER:100\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>EUR<BANKTRANLIST>\n<STMTTRN><DTPOSTED>20261203<TRNAMT>-12.50<FITID>OP-1<NAME>CB LIBRAIRIE</STMTTRN>\n</BANKTRANLIST>\n</STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n";
        $this->send($this->alice, $this->courant, 'releve.ofx', $ofx);
        $text = self::pageText($this->page($this->alice, 'releve.ofx'));
        $this->assertStringContainsString('Fichier : faite Colonnes et réglages : sans objet pour un fichier OFX Vérification : étape en cours Rapport Étape 3 sur 4', $text);
    }

    public function test_the_panel_of_the_home_page_keeps_the_state_its_user_gave_it(): void
    {
        // The browser keeps the panel open or closed as the user left it: Livewire leaves its attributes alone, as on the analyses.
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeHtml('<details class="dash-choose" wire:ignore.self');
    }
}
