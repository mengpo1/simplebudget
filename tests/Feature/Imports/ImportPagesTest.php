<?php

namespace Tests\Feature\Imports;

use App\Imports\CsvProfile;
use App\Livewire\Dashboard;
use App\Livewire\ImportPage;
use App\Livewire\Imports;
use App\Models\Account;
use App\Models\Household;
use App\Models\Import;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The four steps of an import as the user goes through them (AD-015): account and files,
 * reading of the file, preview, confirmation and report; then history and cancellation.
 * Synthetic statements only.
 */
class ImportPagesTest extends TestCase
{
    use ReadsImportPages, RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $joint;

    private const CSV = "Date;Libellé;Montant\r\n02/02/2026;PRLV LOYER FEVRIER;-700,00\r\n13/02/2026;VIR SALAIRE EXEMPLE SA;2 500,00\r\n14/02/2026;CB CAFE DE LA GARE;-1,20\r\n14/02/2026;CB CAFE DE LA GARE;-1,20\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        // The disk Livewire really uploads to during tests, emptied before each of them.
        Storage::fake(FileUploadConfiguration::disk());

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
    }

    private function send(User $user, Account|string $account, string $name, string $content): Testable
    {
        return Livewire::actingAs($user)->test(Imports::class)
            ->set('account', $account instanceof Account ? $account->id : $account)
            ->set('files', [UploadedFile::fake()->createWithContent($name, $content)])
            ->call('receive');
    }

    private function page(User $user, string $id): Testable
    {
        return Livewire::actingAs($user)->test(ImportPage::class, ['id' => $id]);
    }

    /**
     * An OFX statement of the account in euros: its operations (day, amount, identifier, label), then what follows their list.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $operations
     */
    private static function ofx(array $operations, string $balance = ''): string
    {
        $list = implode('', array_map(fn (array $operation) => "<STMTTRN><DTPOSTED>{$operation[0]}<TRNAMT>{$operation[1]}<FITID>{$operation[2]}<NAME>{$operation[3]}</STMTTRN>\n", $operations));

        return "OFXHEADER:100\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>EUR<BANKTRANLIST>\n".$list."</BANKTRANLIST>\n".$balance."</STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n";
    }

    public function test_multi_account_ofx_requires_explicit_distinct_visible_destinations_before_drafts(): void
    {
        $other = Account::factory()->ownedBy($this->bob)->create();
        $first = '<STMTRS><CURDEF>EUR<BANKACCTFROM><ACCTID>SYNTHETIC1234<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><STMTTRN><DTPOSTED>20260201<TRNAMT>-12.50<FITID>same<NAME>FIRST</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>987.50<DTASOF>20260201</LEDGERBAL></STMTRS>';
        $second = '<STMTRS><CURDEF>EUR<BANKACCTFROM><ACCTID>SYNTHETIC5678<ACCTTYPE>SAVINGS</BANKACCTFROM><BANKTRANLIST><STMTTRN><DTPOSTED>20260201<TRNAMT>23.45<FITID>same<NAME>SECOND</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>23.45<DTASOF>20260201</LEDGERBAL></STMTRS>';
        $content = '<OFX><BANKMSGSRSV1><STMTTRNRS>'.$first.$second.'</STMTTRNRS></BANKMSGSRSV1></OFX>';
        $page = $this->send($this->alice, '', 'synthetic-multi.ofx', $content)
            ->assertHasNoErrors()->assertNoRedirect()->assertSee('Compte courant · •••• 1234')->assertSee('Épargne · •••• 5678')
            ->assertDontSee('SYNTHETIC1234')->assertDontSee('SYNTHETIC5678');
        $this->assertSame(0, DB::table('imports')->count());
        $page->call('mapAccounts')->assertHasErrors('destinations');
        $page->set('destinations', [$this->courant->id, $other->id])->call('mapAccounts')->assertHasErrors('destinations');
        $page->set('destinations', [$this->courant->id, $this->courant->id])->call('mapAccounts')->assertHasErrors('destinations');
        $this->assertSame(0, DB::table('imports')->count());
        $page->set('destinations', [$this->courant->id, $this->joint->id])->call('mapAccounts')->assertHasNoErrors()
            ->assertSee('2 relevé(s) reçu(s)');
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        $drafts = DB::table('imports')->get()->keyBy('account_id');
        $this->assertCount(2, $drafts);
        $this->assertSame(0, DB::table('transactions')->count());
        $this->assertSame([-1250], DB::table('import_rows')->where('import_id', $drafts[$this->courant->id]->id)->pluck('amount_cents')->all());
        $this->assertSame([2345], DB::table('import_rows')->where('import_id', $drafts[$this->joint->id]->id)->pluck('amount_cents')->all());
        $this->page($this->alice, $drafts[$this->courant->id]->id)->assertSee('Étape 3 sur 4')->call('showAllLines')->assertSee('FIRST')->assertDontSee('SECOND')->call('confirm')->assertHasNoErrors();
        $this->page($this->alice, $drafts[$this->joint->id]->id)->assertSee('Étape 3 sur 4')->call('showAllLines')->assertSee('SECOND')->assertDontSee('FIRST')->call('confirm')->assertHasNoErrors();
        $this->assertSame(-1250, DB::table('transactions')->where('account_id', $this->courant->id)->sum('amount_cents'));
        $this->assertSame(2345, DB::table('transactions')->where('account_id', $this->joint->id)->sum('amount_cents'));

        // Same content again: duplicates are determined independently for each destination.
        $this->send($this->alice, '', 'again.ofx', $content)->set('destinations', [$this->courant->id, 'ignore'])
            ->call('mapAccounts')->assertHasNoErrors();
        $again = DB::table('imports')->where('status', 'draft')->sole();
        $this->assertSame($this->courant->id, $again->account_id);
        $this->page($this->alice, $again->id)->call('confirm')->assertHasNoErrors();
        $this->assertSame(2, DB::table('transactions')->count());

        $this->send($this->alice, '', 'cancel.ofx', $content)->call('cancelMapping')->assertHasNoErrors();
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        $this->assertSame(0, DB::table('imports')->where('status', 'draft')->count());
    }

    public function test_a_csv_statement_goes_through_the_four_steps(): void
    {
        // Step 1: account and file. A single file leads straight to its next step.
        $draft = fn (string $name = 'releve-fevrier.csv') => DB::table('imports')->where('filename', $name)->first();
        $this->send($this->alice, $this->courant, 'releve-fevrier.csv', self::CSV)->assertHasNoErrors()->assertRedirect(route('imports.show', ['id' => $draft()->id]));
        $this->assertSame(['draft', 'csv', null], [$draft()->status, $draft()->format, $draft()->previewed_at]);
        $this->assertSame(0, DB::table('import_rows')->count());

        // Step 2: the form is filled from the file, for the user to check. A day above 12 settles the date format.
        $page = $this->page($this->alice, $draft()->id)->assertSee('Étape 2 sur 4')
            ->assertSet('settings.delimiter', ';')->assertSet('settings.date_column', 'Date')->assertSet('settings.label_column', 'Libellé')
            ->assertSet('settings.amount_column', 'Montant')->assertSet('settings.date_format', 'd/m/Y')->assertSet('settings.decimal_separator', ',')
            // The space of "2 500,00" is proposed too (IMPORT-01): it is no longer for the user to find out.
            ->assertSet('settings.thousands_separator', ' ')
            ->assertSee('PRLV LOYER FEVRIER');
        // A wrong setting is said, and nothing is read: the four lines are announced as not importable, with their reason.
        $page->set('settings.date_format', 'Y-m-d')->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4')->assertSee('Ligne invalide')
            ->assertSee('4 ligne(s) sur 4 ne peuvent pas être importées')->assertSee('4 ligne(s) — Date illisible.');
        $this->assertSame(4, DB::table('import_rows')->whereNotNull('error')->count());
        $page->call('remap')->assertSee('Étape 2 sur 4')->set('settings.decimal_separator', '')->call('preview')->assertHasErrors('settings');

        // Read properly, and kept as a profile.
        $page->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('saveProfile', true)->set('profileName', 'Banque Exemple')
            ->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4');
        $this->assertSame(['Banque Exemple'], DB::table('import_profiles')->where('user_id', $this->alice->id)->pluck('name')->all());

        // Step 3: the preview announces everything, and nothing is written yet.
        $summary = $page->viewData('summary');
        $this->assertSame([4, ['new' => 4], ['created' => 4]], [$summary['lines'], $summary['classes'], $summary['outcomes']]);
        // In: 2 500,00. Out: -700,00 - 1,20 - 1,20 = -702,40.
        $this->assertSame([250000, -70240, 250000, -70240], [$summary['in'], $summary['out'], $summary['created_in'], $summary['created_out']]);
        $this->assertSame(['2026-02-02', '2026-02-14'], [$summary['from']->toDateString(), $summary['to']->toDateString()]);
        $page->assertSee('du 02/02/2026 au 14/02/2026')->assertSee('Rien n\'est encore écrit dans le registre', false);
        $this->assertSame(0, DB::table('transactions')->count());

        // One line is left out by choice.
        $page->call('decide', 3, 'skip')->assertHasNoErrors();
        $this->assertSame(['created' => 3, 'skipped' => 1], $page->viewData('summary')['outcomes']);

        // Step 4: confirmation and report.
        $page->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4')->assertSee('Banque Exemple');
        $this->assertStringContainsString('Résultat Créées 3 ', self::pageText($page));
        $this->assertSame(3, DB::table('transactions')->count());
        // 1 000,00 - 700,00 + 2 500,00 - 1,20 = 2 798,80.
        $this->assertSame(279880, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
        $this->assertNull($draft()->source);

        // The history shows it, and the next statement of this account is read at once with the settings of this import,
        // under the name of the profile that still says the same (DESIGN.md §4.4).
        Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('releve-fevrier.csv')->assertSee('3 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 1 ignorée(s), 0 invalide(s)');
        $this->send($this->alice, $this->courant, 'releve-fevrier-bis.csv', self::CSV)->assertRedirect(route('imports.show', ['id' => $draft('releve-fevrier-bis.csv')->id]));
        $this->assertNotNull($draft('releve-fevrier-bis.csv')->previewed_at);
        $this->assertSame([$draft()->settings, 'Banque Exemple'], [$draft('releve-fevrier-bis.csv')->settings, $draft('releve-fevrier-bis.csv')->profile_name]);
        $next = $this->page($this->alice, $draft('releve-fevrier-bis.csv')->id)->assertSee('Étape 3 sur 4')
            ->assertSee('Fichier lu avec les réglages de votre import confirmé le '.CarbonImmutable::now()->format('d/m/Y').' sur ce compte (« releve-fevrier.csv »)', false);
        // Three lines are there already; the coffee left out the first time has one twin in the register, so one of the two is new.
        $this->assertEquals(['new' => 1, 'probable' => 3], $next->viewData('summary')['classes']);
        $next->assertSee('Ce fichier a déjà été importé dans ce compte');
        $next->call('confirm')->assertHasNoErrors();
        $this->assertSame(4, DB::table('transactions')->count());
        $this->assertSame(279760, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
    }

    public function test_an_ofx_statement_skips_the_reading_step_and_shows_its_balance(): void
    {
        $ofx = (string) file_get_contents(base_path('tests/Fixtures/statements/statement-sgml.ofx'));

        $this->send($this->alice, $this->courant, 'releve.ofx', $ofx)->assertHasNoErrors();
        $import = DB::table('imports')->first();
        $this->assertSame(['ofx', 'draft'], [$import->format, $import->status]);
        $this->assertNotNull($import->previewed_at);
        $this->assertNotNull($import->statement_balance_on);

        $page = $this->page($this->alice, $import->id)->assertSee('Étape 3 sur 4')->assertSee('Solde indiqué par le relevé')->assertDontSee('Modifier la lecture du fichier');
        $lines = DB::table('import_rows')->count();
        $page->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertSame($lines, DB::table('transactions')->count());
        $this->assertSame(0, DB::table('transactions')->where('kind', 'adjustment')->count());

        // The statement says 1 534,21 at the end of May. The register says 1 000,00 + 1 193,88 (the twelve
        // operations of the file) = 2 193,88: a gap of 1 534,21 - 2 193,88 = -659,67, shown and nothing more.
        $this->assertSame([153421, '2026-05-31', 12], [$import->statement_balance_cents, $import->statement_balance_on, $lines]);
        $this->assertSame(219388, $this->courant->balanceOn(CarbonImmutable::parse('2026-05-31')));
        $html = preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $page->html());
        $this->assertStringContainsString('Solde calculé aujourd\'hui à cette date : 2 193,88 €, soit un écart de <strong>-659,67 €</strong>', $html);
        $this->assertStringContainsString('Rien n\'est ajusté automatiquement', $html);
        $this->assertSame(100000, DB::table('accounts')->where('id', $this->courant->id)->value('opening_balance_cents'));
    }

    public function test_the_report_and_the_history_count_the_five_results_apart(): void
    {
        // A first statement: two operations, created.
        $first = [['20260302', '-45.00', 'OP-01', 'PRLV ASSURANCE DEMO'], ['20260303', '-12.30', 'OP-02', 'CB BOULANGERIE DEMO']];
        $this->actingAs($this->alice);
        $earlier = Import::start($this->courant, 'releve-debut-mars.ofx', self::ofx($first));
        $earlier->confirm($earlier->state());
        // An operation entered by hand, that the bank dates the day after and words otherwise.
        $byHand = Transaction::factory()->on($this->courant)->create(['amount_cents' => -6000, 'booked_on' => '2026-03-05', 'label' => 'Marché']);

        // The second statement has fifteen lines, and a different number of them for each result:
        //  - lines 1 and 2: the operations of the first statement, under the same identifiers — 2 certain duplicates;
        //  - line 3: the operation entered by hand — 1 matched;
        //  - lines 4 to 6: 3 created;
        //  - lines 7 to 10: 4 left out by choice;
        //  - lines 11 to 15: 5 invalid (three decimals are never read on a guess).
        $second = [
            ...$first,
            ['20260306', '-60.00', 'OP-03', 'CB MARCHE DEMO'],
            ['20260309', '-10.00', 'OP-04', 'CB LIBRAIRIE DEMO'], ['20260310', '-20.00', 'OP-05', 'CB PHARMACIE DEMO'], ['20260311', '50.00', 'OP-06', 'VIR RECU DEMO'],
            ['20260312', '-1.11', 'OP-07', 'CB ECARTEE UN'], ['20260313', '-2.22', 'OP-08', 'CB ECARTEE DEUX'], ['20260314', '-3.33', 'OP-09', 'CB ECARTEE TROIS'], ['20260315', '-4.44', 'OP-10', 'CB ECARTEE QUATRE'],
            ['20260316', '-9.991', 'OP-11', 'CB ILLISIBLE UN'], ['20260317', '-9.992', 'OP-12', 'CB ILLISIBLE DEUX'], ['20260318', '-9.993', 'OP-13', 'CB ILLISIBLE TROIS'],
            ['20260319', '-9.994', 'OP-14', 'CB ILLISIBLE QUATRE'], ['20260320', '-9.995', 'OP-15', 'CB ILLISIBLE CINQ'],
        ];
        $this->send($this->alice, $this->courant, 'releve-mars.ofx', self::ofx($second))->assertHasNoErrors();
        $id = DB::table('imports')->where('filename', 'releve-mars.ofx')->value('id');

        // The comparison with the register is what it was: nothing here changes it.
        $page = $this->page($this->alice, $id)->assertSee('Étape 3 sur 4');
        $this->assertEquals(['certain' => 2, 'probable' => 1, 'new' => 7, 'invalid' => 5], $page->viewData('summary')['classes']);
        foreach ([7, 8, 9, 10] as $position) {
            $page->call('decide', $position, 'skip')->assertHasNoErrors();
        }
        // The preview announces the five results apart…
        $this->assertStringContainsString('En confirmant À créer 3 ', self::pageText($page));
        $this->assertStringContainsString('Déjà dans le registre, à rapprocher 1 ', self::pageText($page));
        $this->assertStringContainsString('Doublons certains 2 ', self::pageText($page));
        $this->assertStringContainsString('À ignorer 4 ', self::pageText($page));
        $this->assertStringContainsString('Invalides 5 ', self::pageText($page));
        $this->assertStringContainsString('À trancher 0 ', self::pageText($page));
        $page->assertDontSee('déjà présente(s)'); // harness:absent-on-purpose wording retired by AD-031: it added matched lines and certain duplicates together

        // …and so does the report, in its sentence and line by line.
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4')->assertDontSee('déjà présente(s)'); // harness:absent-on-purpose wording retired by AD-031, as above
        $this->assertStringContainsString('Résultat Créées 3 ', self::pageText($page));
        $this->assertStringContainsString('Rapprochées 1 ', self::pageText($page));
        $this->assertStringContainsString('Doublons certains 2 ', self::pageText($page));
        $this->assertStringContainsString('Ignorées 4 ', self::pageText($page));
        $this->assertStringContainsString('Invalides 5 ', self::pageText($page));
        $page->call('showAllLines');
        $this->assertEquals(['created' => 3, 'matched' => 1, 'duplicate' => 2, 'skipped' => 4, 'invalid' => 5], $page->viewData('summary')['outcomes']);
        $this->assertSame(
            ['Doublon certain', 'Doublon certain', 'Rapprochée', 'Créée', 'Créée', 'Créée', 'Ignorée', 'Ignorée', 'Ignorée', 'Ignorée', 'Invalide', 'Invalide', 'Invalide', 'Invalide', 'Invalide'],
            collect($page->viewData('rows')->items())->map(fn ($row) => $row->outcome->label())->all(),
        );
        // These are the results recorded with each line when the import was confirmed, as they always were.
        $this->assertSame(
            ['duplicate', 'duplicate', 'matched', 'created', 'created', 'created', 'skipped', 'skipped', 'skipped', 'skipped', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid'],
            DB::table('import_rows')->where('import_id', $id)->orderBy('position')->pluck('outcome')->all(),
        );
        // The matched line is tied to the operation entered by hand, left as it was; duplicates, ignored and invalid lines create nothing.
        $this->assertSame($byHand->id, DB::table('import_rows')->where('import_id', $id)->where('position', 3)->value('transaction_id'));
        $this->assertSame(['Marché', -6000, '2026-03-05'], [$byHand->fresh()->label, $byHand->fresh()->amount_cents, $byHand->fresh()->booked_on->toDateString()]);
        $this->assertSame(6, DB::table('transactions')->count());
        // 1 000,00 - 45,00 - 12,30 - 60,00 - 10,00 - 20,00 + 50,00 = 902,70.
        $this->assertSame(90270, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));

        // The history gives the five counts of each import.
        Livewire::actingAs($this->alice)->test(Imports::class)
            ->assertSee('2 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 0 ignorée(s), 0 invalide(s)')
            ->assertSee('3 créée(s), 1 rapprochée(s), 2 doublon(s) certain(s), 4 ignorée(s), 5 invalide(s)')
            ->assertDontSee('déjà présente(s)'); // harness:absent-on-purpose wording retired by AD-031, as above
        // Bob, of the same household, does not see this account: neither its imports nor any of their counts.
        Livewire::actingAs($this->bob)->test(Imports::class)->assertSee('Aucun import pour l\'instant', false)
            ->assertDontSee('releve-mars.ofx')->assertDontSee('doublon(s) certain(s)')->assertDontSee('rapprochée(s)');
        $this->page($this->bob, $id)->assertNotFound();
    }

    public function test_a_statement_without_operation_is_taken_for_its_dated_balance_and_refused_without_one(): void
    {
        // Neither an operation nor a balance with its day: refused when received, with its reason. No draft, nothing to confirm.
        foreach (['releve-sans-rien.ofx' => '', 'releve-solde-sans-jour.ofx' => '<LEDGERBAL><BALAMT>1250.00</LEDGERBAL>'] as $name => $balance) {
            $this->send($this->alice, $this->courant, $name, self::ofx([], $balance))->assertHasErrors('files')
                ->assertSee($name)->assertSee('ne contient ni opération ni solde daté')->assertSee('Aucun import pour l\'instant', false);
        }
        $this->assertSame([0, 0], [DB::table('imports')->count(), DB::table('transactions')->count()]);
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());

        // A balance with its day and no operation: previewed at once, nothing invalid in it, nothing asked.
        $this->send($this->alice, $this->courant, 'releve-solde-seul.ofx', self::ofx([], '<LEDGERBAL><BALAMT>1250.00<DTASOF>20260228</LEDGERBAL>'))->assertHasNoErrors();
        $import = DB::table('imports')->first();
        $this->assertSame(['releve-solde-seul.ofx', 'draft', 125000, '2026-02-28'], [$import->filename, $import->status, $import->statement_balance_cents, $import->statement_balance_on]);
        $page = $this->page($this->alice, $import->id)->assertSee('Étape 3 sur 4')->assertSee('Solde indiqué par le relevé au 28/02/2026')
            ->assertDontSee('ne peuvent pas être importées')->assertDontSee('J\'importe ce relevé sans', false)->assertDontSee('rien à confirmer');
        $page->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');

        // Confirmed, it holds no line and writes no operation: its balance is compared with the register, and nothing is adjusted.
        // The register says 1 000,00 at the end of February (the opening balance); the statement says 1 250,00: a gap of 250,00.
        $this->assertSame(['confirmed', 0, 0], [DB::table('imports')->value('status'), DB::table('import_rows')->count(), DB::table('transactions')->count()]);
        $html = preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $page->html());
        $this->assertStringContainsString('Solde calculé aujourd\'hui à cette date : 1 000,00 €, soit un écart de <strong>250,00 €</strong>', $html);
        $this->assertSame(100000, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
        Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('releve-solde-seul.ofx')
            ->assertSee('0 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 0 ignorée(s), 0 invalide(s)');
    }

    public function test_what_is_not_a_statement_or_not_for_this_account_is_refused(): void
    {
        $bobPrivate = Account::factory()->ownedBy($this->bob)->create();
        $archived = Account::factory()->ownedBy($this->alice)->create();
        $archived->forceFill(['archived_at' => now()])->save();

        // An account that is unknown, out of reach or archived: one and the same answer.
        $answers = [];
        foreach (['', 'x', (string) Str::uuid(), $bobPrivate->id, $archived->id] as $account) {
            $page = $this->send($this->alice, $account, 'releve.csv', self::CSV)->assertHasErrors('account');
            $answers[] = $account === '' ? null : $page->errors()->first('account');
        }
        $this->assertCount(1, array_unique(array_filter($answers)));

        // No file; a file too big; a file that is not text: refused, each with its reason.
        Livewire::actingAs($this->alice)->test(Imports::class)->set('account', $this->courant->id)->call('receive')->assertHasErrors('files');
        Livewire::actingAs($this->alice)->test(Imports::class)->set('account', $this->courant->id)
            ->set('files', [UploadedFile::fake()->create('gros.csv', 6000)])->call('receive')->assertHasErrors();
        $this->send($this->alice, $this->courant, 'photo.csv', "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x01\x00")->assertHasErrors('files')->assertSee('photo.csv');

        // Eleven files at once: refused as a whole.
        Livewire::actingAs($this->alice)->test(Imports::class)->set('account', $this->courant->id)
            ->set('files', array_map(fn (int $n) => UploadedFile::fake()->createWithContent("r{$n}.csv", self::CSV), range(1, 11)))
            ->call('receive')->assertHasErrors('files');

        $this->assertSame(0, DB::table('imports')->count());
        $this->assertSame(0, DB::table('transactions')->count());
        // Refused for whatever reason, a statement does not stay on the disk.
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
    }

    public function test_several_files_become_several_drafts_and_the_uploaded_copies_are_erased(): void
    {
        $other = "Date;Libellé;Montant\r\n20/02/2026;REMBOURSEMENT TROP PERCU;12,00\r\n";
        $page = Livewire::actingAs($this->alice)->test(Imports::class)->set('account', $this->courant->id)
            ->set('files', [UploadedFile::fake()->createWithContent('a.csv', self::CSV), UploadedFile::fake()->createWithContent('b.csv', $other)]);
        // Uploaded, not yet submitted: two files and the two notes Livewire keeps beside them.
        $this->assertCount(4, FileUploadConfiguration::storage()->allFiles());
        $page->call('receive')->assertHasNoErrors()->assertNoRedirect();

        $this->assertSame(['a.csv', 'b.csv'], DB::table('imports')->where('status', 'draft')->orderBy('filename')->pluck('filename')->all());
        $page->assertSee('Imports à terminer')->assertSee('a.csv')->assertSee('b.csv');
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles(), 'No uploaded copy, and no note about it, outlives the request.');

        // Giving one up erases it; the other goes on.
        $page->call('abandon', DB::table('imports')->where('filename', 'a.csv')->value('id'))->assertHasNoErrors();
        $this->assertSame(['b.csv'], DB::table('imports')->pluck('filename')->all());
    }

    public function test_a_draft_left_for_too_long_is_erased(): void
    {
        $this->actingAs($this->alice);
        $old = Import::start($this->courant, 'ancien.csv', self::CSV);
        $recent = Import::start($this->courant, 'recent.csv', self::CSV);
        DB::table('imports')->where('id', $old->id)->update(['created_at' => now()->subDays(Import::DRAFT_DAYS)->subMinute()]);
        DB::table('imports')->where('id', $recent->id)->update(['created_at' => now()->subDays(Import::DRAFT_DAYS)->addHour()]);

        // An import confirmed long ago is the history of the account: it is not a draft, and stays.
        $kept = Import::start($this->courant, 'confirme.csv', self::CSV);
        $kept->read(new CsvProfile(delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ', dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant'));
        $kept->confirm();
        $cancelled = Import::start($this->courant, 'annule.csv', "Date;Libellé;Montant\r\n20/02/2026;X;1,00\r\n");
        $cancelled->read(new CsvProfile(delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ', dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant'));
        $cancelled->confirm();
        $cancelled->cancel();
        DB::table('imports')->whereIn('id', [$kept->id, $cancelled->id])->update(['created_at' => now()->subYear()]);

        // Exactly DRAFT_DAYS days old, at a frozen instant: kept by the page, and counted.
        $this->travelTo(now()->startOfSecond());
        $limit = Import::start($this->courant, 'limite.csv', self::CSV);
        DB::table('imports')->where('id', $limit->id)->update(['created_at' => now()->subDays(Import::DRAFT_DAYS)]);
        // Before the page is opened, the home page already counts only the drafts the page will keep.
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeHtml('<span class="count hot">2</span>Imports à terminer</a>');
        // Opening the page, by anybody, erases the drafts that are too old, and nothing else.
        Livewire::actingAs($this->bob)->test(Imports::class);
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeHtml('<span class="count hot">2</span>Imports à terminer</a>');
        $this->assertSame(['annule.csv', 'confirme.csv', 'limite.csv', 'recent.csv'], DB::table('imports')->orderBy('filename')->pluck('filename')->all());
        $this->assertSame(5, DB::table('import_rows')->count());
    }

    public function test_imports_are_shown_only_to_those_who_see_the_account(): void
    {
        $this->actingAs($this->alice);
        $private = Import::start($this->courant, 'prive-alice.csv', self::CSV);
        $draftOnJoint = Import::start($this->joint, 'brouillon-joint.csv', self::CSV);
        $jointContent = "Date;Libellé;Montant\r\n03/02/2026;CB BOULANGERIE;-4,20\r\n";
        $this->send($this->alice, $this->joint, 'joint.csv', $jointContent);
        $confirmed = DB::table('imports')->where('filename', 'joint.csv')->value('id');
        $this->page($this->alice, $confirmed)->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->call('preview')->call('confirm')->assertHasNoErrors();

        // Bob: the confirmed import of the joint account, with its author, and nothing of the rest.
        Livewire::actingAs($this->bob)->test(Imports::class)
            ->assertSee('joint.csv')->assertSee('Alice Martin')
            ->assertDontSee('prive-alice.csv')->assertDontSee('brouillon-joint.csv')->assertDontSee('Courant Alice')->assertDontSee('Imports à terminer');
        // The home page counts the drafts as the page of the imports lists them: Alice's two, none for Bob.
        Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('Imports à terminer')->assertSee('brouillon-joint.csv')->assertSee('prive-alice.csv');
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeHtml('<span class="count hot">2</span>Imports à terminer</a>');
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeHtml('<span class="count">0</span>Imports à terminer</a>');
        $this->page($this->bob, $confirmed)->assertOk()->call('showAllLines')->assertSee('CB BOULANGERIE');
        // A private import, a draft of somebody else, an unknown or malformed identifier: the same "not found".
        foreach ([$private->id, $draftOnJoint->id, (string) Str::uuid(), 'x'] as $id) {
            $this->actingAs($this->bob)->get('/imports/'.$id)->assertNotFound();
        }
        // Forged calls from a page he may open reach nothing else.
        foreach ([$private->id, $draftOnJoint->id] as $id) {
            $this->page($this->bob, $confirmed)->set('importId', $id)->assertNotFound();
            Livewire::actingAs($this->bob)->test(Imports::class)->call('abandon', $id)->assertNotFound();
        }
        $this->assertSame(['brouillon-joint.csv' => 'draft', 'joint.csv' => 'confirmed', 'prive-alice.csv' => 'draft'], DB::table('imports')->orderBy('filename')->pluck('status', 'filename')->all());

        // The profiles of Alice are hers: Bob's reading step offers none, and cannot load one by its number.
        DB::table('import_profiles')->insert(['user_id' => $this->alice->id, 'name' => 'Profil secret', 'settings' => json_encode(['date_format' => 'Ymd']), 'created_at' => now(), 'updated_at' => now()]);
        $this->send($this->bob, $this->joint, 'bob.csv', $jointContent);
        $bobs = $this->page($this->bob, DB::table('imports')->where('filename', 'bob.csv')->value('id'))->assertDontSee('Profil secret');
        $bobs->set('profileId', (string) DB::table('import_profiles')->value('id'))->assertSet('profileId', '')->assertSet('profileName', '');
        $bobs->set('profileId', (string) DB::table('import_profiles')->value('id'))->call('deleteProfile');
        $this->assertSame(1, DB::table('import_profiles')->count());
    }

    public function test_bank_labels_are_shown_as_text_never_as_markup(): void
    {
        // In a label, in a bank reference, in the name of the file (no slash in it: it is kept whole).
        $hostile = "Date;Libellé;Montant;Référence\r\n02/02/2026;<script>alert('x')</script><img src=x onerror=alert(1)>;-10,00;<u>REF</u>\r\n";
        $this->send($this->alice, $this->courant, '<i>releve<b>.csv', $hostile);
        $id = DB::table('imports')->value('id');
        $this->assertSame('<i>releve<b>.csv', DB::table('imports')->value('filename'));

        // While it waits in the list of imports to finish, too.
        $waiting = Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('Imports à terminer')->html();
        $this->assertStringNotContainsString('<i>releve', $waiting);
        $this->assertStringContainsString('&lt;i&gt;releve&lt;b&gt;.csv', $waiting);

        $page = $this->page($this->alice, $id);
        $read = fn () => $page->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.reference_column', 'Référence')->call('preview')->call('showAllLines');
        foreach (['step 2' => fn () => $page, 'step 3' => $read, 'step 4' => fn () => $page->call('confirm')] as $step => $go) {
            $html = $go()->assertHasNoErrors()->html();
            foreach (['<script>alert', '<img src=x', '<i>releve', '<u>REF'] as $markup) {
                $this->assertStringNotContainsString($markup, $html, $step);
            }
            $this->assertStringContainsString('&lt;script&gt;alert', $html, $step);
            $this->assertStringContainsString('&lt;i&gt;releve&lt;b&gt;.csv', $html, $step);
        }
        $this->assertStringContainsString('&lt;u&gt;REF&lt;/u&gt;', $page->html());
        $list = Livewire::actingAs($this->alice)->test(Imports::class)->html();
        $this->assertStringNotContainsString('<i>releve', $list);
        $this->assertStringContainsString('&lt;i&gt;releve&lt;b&gt;.csv', $list);
    }

    public function test_what_is_confirmed_is_what_the_screen_showed(): void
    {
        $this->send($this->alice, $this->courant, 'releve.csv', self::CSV);
        $id = DB::table('imports')->value('id');
        $read = fn (Testable $page) => $page->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ');

        // Two windows on the same draft. The first shows the statement as it is.
        $first = $read($this->page($this->alice, $id))->call('preview')->assertHasNoErrors();
        // A mere choice made in another window is enough: the first one no longer shows what would be written.
        $other = $this->page($this->alice, $id);
        $other->call('decide', 4, 'skip')->assertHasNoErrors();
        $first->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());
        $other->call('decide', 4, 'default')->assertHasNoErrors();
        // The second reads it again with the signs reversed, and leaves a line out.
        $second = $read($this->page($this->alice, $id)->call('remap'))->set('settings.invert_sign', '1')->call('preview')->assertHasNoErrors();
        $second->call('decide', 1, 'skip')->assertHasNoErrors();

        // The first window confirms what it shows, which is no longer the draft: refused, nothing written.
        $first->call('confirm')->assertHasErrors('import');
        $this->assertSame([0, 'draft'], [DB::table('transactions')->count(), DB::table('imports')->value('status')]);
        // It now shows the draft as it is; the user sees the reversed signs, and puts things right before confirming.
        $this->assertSame([70240, -250000], [$first->viewData('summary')['in'], $first->viewData('summary')['out']]);
        $read($first->call('remap'))->set('settings.invert_sign', '0')->call('preview')->call('confirm')->assertHasNoErrors();
        $this->assertSame([-70000, -120, -120, 250000], DB::table('transactions')->orderBy('amount_cents')->pluck('amount_cents')->all());

        // A second click, or the other window: said plainly, nothing written twice, no "not found".
        $second->call('confirm')->assertOk()->assertHasErrors('import');
        $first->call('confirm')->assertOk()->assertHasErrors('import');
        $this->assertSame(4, DB::table('transactions')->count());
    }

    public function test_the_sign_of_debits_is_stated_in_the_profile_and_a_contrary_line_is_shown_not_imported(): void
    {
        $statement = "Date;Libellé;Débit;Crédit\r\n02/02/2026;PRLV LOYER FEVRIER;700,00;\r\n03/02/2026;ANNULATION FRAIS;-12,00;\r\n13/02/2026;VIR SALAIRE EXEMPLE SA;;2 500,00\r\n";
        // A profile saved before the sign of debits was asked: it says nothing about it.
        DB::table('import_profiles')->insert(['user_id' => $this->alice->id, 'name' => 'Ancien profil', 'created_at' => now(), 'updated_at' => now(), 'settings' => json_encode([
            'delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => true, 'skip_lines' => 0, 'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => ' ',
            'date_column' => 'Date', 'label_columns' => ['Libellé'], 'amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit',
        ])]);
        $this->send($this->alice, $this->courant, 'debit-credit.csv', $statement);
        $page = $this->page($this->alice, DB::table('imports')->value('id'))
            ->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ')
            ->set('settings.amounts', 'two')->set('settings.debit_column', 'Débit')->set('settings.credit_column', 'Crédit');

        // Nothing is proposed for the sign of debits, and nothing is read until the user states it —
        // with the settings typed here as with the old profile.
        $page->assertSet('settings.debit_sign', '')->assertSee('Écriture des débits')->call('preview')->assertHasErrors('settings');
        $page->set('profileId', (string) DB::table('import_profiles')->where('name', 'Ancien profil')->value('id'))
            ->assertSet('settings.debit_column', 'Débit')->assertSet('settings.debit_sign', '')->call('preview')->assertHasErrors('settings');
        $this->assertSame(0, DB::table('import_rows')->count());

        // Stated positive: the rent is an expense; the debit written negative is shown, counted, and not imported.
        $page->set('settings.debit_sign', 'positive')->set('saveProfile', true)->set('profileName', 'Banque à deux colonnes')->call('preview')->assertHasNoErrors();
        $summary = $page->viewData('summary');
        $this->assertSame([3, 1, ['new' => 2, 'invalid' => 1]], [$summary['lines'], $summary['sign_mismatches'], $summary['classes']]);
        $this->assertSame([250000, -70000], [$summary['in'], $summary['out']]);
        $page->assertSee('1 ligne(s) portent un débit de signe contraire à la convention du profil')->assertSee('contre-passation possible');
        // The line is shown as the file gives it, to be checked and entered by hand.
        $page->call('showAllLines')->assertSee('Dans le fichier : 03/02/2026 · ANNULATION FRAIS · -12,00');
        $page->call('decide', 2, 'create')->assertHasErrors('import');   // not importable by a click: checked and entered by hand
        // Importing the two other lines without it is stated by the user (IMPORT-01), never assumed.
        $page->assertSee('1 ligne(s) sur 3 ne peuvent pas être importées')->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();
        $this->assertSame([-70000, 250000], DB::table('transactions')->orderBy('amount_cents')->pluck('amount_cents')->all());
        // 1 000,00 - 700,00 + 2 500,00 = 2 800,00: the reversal of 12,00 is neither an expense nor an income.
        $this->assertSame(280000, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
        $this->assertSame('positive', json_decode(DB::table('import_profiles')->where('name', 'Banque à deux colonnes')->value('settings'), true)['debit_sign']);
        // The report still says it.
        $page->assertSee('1 ligne(s) portent un débit de signe contraire à la convention du profil');

        // Stated negative, the same file is read as stated — the line of -12,00 is then a debit — and the rent,
        // written the other way, is refused rather than turned into an income: the user sees the profile disagrees with the file.
        $this->send($this->alice, $this->courant, 'debit-credit-bis.csv', $statement);
        // Read at once as the import just confirmed says — debits positive —, then read again as stated now.
        $other = $this->page($this->alice, DB::table('imports')->where('filename', 'debit-credit-bis.csv')->value('id'))->assertSee('Étape 3 sur 4')
            ->assertSee('1 ligne(s) portent un débit de signe contraire à la convention du profil')->call('remap')
            ->set('profileId', (string) DB::table('import_profiles')->where('name', 'Banque à deux colonnes')->value('id'))->assertSet('settings.debit_sign', 'positive')
            ->set('settings.debit_sign', 'negative')->call('preview')->assertHasNoErrors();
        $this->assertSame(1, $other->viewData('summary')['sign_mismatches']);
        $this->assertSame([null, -1200, 250000], DB::table('import_rows')->where('import_id', DB::table('imports')->where('filename', 'debit-credit-bis.csv')->value('id'))->orderBy('position')->pluck('amount_cents')->all());
    }

    public function test_a_reference_column_is_an_identifier_only_when_the_user_says_so(): void
    {
        $statement = "Date;Libellé;Montant;Référence\r\n05/02/2026;CB CAFE DE LA GARE;-1,20;OP-0001\r\n06/02/2026;VIR SALAIRE EXEMPLE SA;2 500,00;OP-0002\r\n";
        $read = fn (string $name, string $nature) => $this->page($this->alice, DB::table('imports')->where('filename', $name)->value('id'))
            ->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ')
            ->set('settings.reference_column', 'Référence')->set('settings.reference_is_unique', $nature)->call('preview')->assertHasNoErrors();

        // By default a reference column is a reference of some kind.
        $this->send($this->alice, $this->courant, 'a.csv', $statement);
        $this->page($this->alice, DB::table('imports')->value('id'))->assertSet('settings.reference_is_unique', '0')->assertSee('Nature de cette référence');
        $read('a.csv', '0')->call('confirm')->assertHasNoErrors();
        $this->assertSame(false, json_decode(DB::table('imports')->value('settings'), true)['reference_is_unique']);

        // The next statement is read at once the same way (the settings of the last import confirmed): probable, never certain.
        $this->send($this->alice, $this->courant, 'b.csv', $statement);
        $second = $this->page($this->alice, DB::table('imports')->where('filename', 'b.csv')->value('id'))->assertSee('Étape 3 sur 4')
            ->assertDontSee('est lue comme l\'identifiant unique', false);
        $this->assertEquals(['probable' => 2], $second->viewData('summary')['classes']);
        // Stated as unique identifiers, and confirmed once (a second later): from then on the same statement is a certain duplicate.
        $this->travel(1)->seconds();
        $second->call('remap')->assertSet('settings.reference_column', 'Référence')->set('settings.reference_is_unique', '1')
            ->call('preview')->assertHasNoErrors()->call('confirm')->assertHasNoErrors();
        $this->send($this->alice, $this->courant, 'c.csv', $statement);
        $third = $this->page($this->alice, DB::table('imports')->where('filename', 'c.csv')->value('id'));
        $this->assertEquals(['certain' => 2], $third->viewData('summary')['classes']);
        // That declaration, taken from the import before, is said where the certain duplicates are counted (R-15).
        $this->assertStringContainsString('La colonne « Référence » est lue comme l\'identifiant unique de chaque opération, comme vous l\'avez déclaré : une ligne de même identifiant, même jour et même montant qu\'une ligne déjà importée sur ce compte est un doublon certain, écartée sans choix.', self::pageText($third));
        $this->assertTrue(json_decode(DB::table('imports')->where('filename', 'c.csv')->value('settings'), true)['reference_is_unique']);
        $this->assertSame(2, DB::table('transactions')->count());
    }

    public function test_another_reference_column_is_any_reference_until_the_user_says_otherwise(): void
    {
        // Two columns that could be taken for references: the identifier of the operation, and the mandate.
        $statement = "Date;Libellé;Montant;Identifiant;Mandat\r\n05/02/2026;PRLV ABO A;-30,00;OP-0001;MANDAT-7\r\n05/03/2026;PRLV ABO A;-30,00;OP-0002;MANDAT-7\r\n";
        $this->send($this->alice, $this->courant, 'a.csv', $statement);
        $id = DB::table('imports')->value('id');
        $stored = fn (): array => json_decode(DB::table('imports')->where('id', $id)->value('settings'), true);
        $page = $this->page($this->alice, $id)
            ->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ')
            ->set('settings.reference_column', 'Identifiant')->set('settings.reference_is_unique', '1')->assertSet('settings.reference_is_unique', '1');

        // Choosing the other column takes the nature back to "any reference", on the screen — the choice of a
        // column is sent at once, so that the form shows it — and in what is read.
        $page->assertSeeHtml('wire:model.live="settings.reference_column"');
        $page->set('settings.reference_column', 'Mandat')->assertSet('settings.reference_is_unique', '0')
            ->call('preview')->assertHasNoErrors();
        $this->assertSame(['Mandat', false], [$stored()['reference_column'], $stored()['reference_is_unique']]);

        // Whatever the same request says of the nature, before or after the column: said of another column, it does not count.
        $page->call('remap')->set('settings.reference_is_unique', '1')->call('preview')->assertHasNoErrors();
        $this->assertSame(['Mandat', true], [$stored()['reference_column'], $stored()['reference_is_unique']]);
        $page->call('remap')->update(updates: ['settings.reference_is_unique' => '1', 'settings.reference_column' => 'Identifiant'])
            ->assertSet('settings.reference_column', 'Identifiant')->assertSet('settings.reference_is_unique', '0');
        $page->set('settings.reference_is_unique', '1')
            ->update(updates: ['settings.reference_column' => 'Mandat', 'settings.reference_is_unique' => '1'])->assertSet('settings.reference_is_unique', '0')
            ->call('preview')->assertHasNoErrors();
        $this->assertSame(['Mandat', false], [$stored()['reference_column'], $stored()['reference_is_unique']]);

        // Stated again for the column now chosen, it holds; and a saved profile keeps what was said of its own column.
        $page->call('remap')->set('settings.reference_column', 'Identifiant')->set('settings.reference_is_unique', '1')
            ->set('saveProfile', true)->set('profileName', 'Ma banque')->call('preview')->assertHasNoErrors();
        $this->assertSame(['Identifiant', true], [$stored()['reference_column'], $stored()['reference_is_unique']]);
        $page->call('remap')->set('settings.reference_column', 'Mandat')->assertSet('settings.reference_is_unique', '0')
            ->set('profileId', (string) DB::table('import_profiles')->value('id'))
            ->assertSet('settings.reference_column', 'Identifiant')->assertSet('settings.reference_is_unique', '1');

        // The same when the whole form comes at once, and when the file is cut into columns otherwise —
        // another separator, a first line that is no longer a header, lines skipped: a column of the
        // same name, or of the same number, may then be another one. The encoding cuts nothing.
        $page->set('settings', ['reference_column' => 'Mandat', 'reference_is_unique' => '1'] + $page->get('settings'))
            ->assertSet('settings.reference_column', 'Mandat')->assertSet('settings.reference_is_unique', '0');
        foreach (['delimiter' => ',', 'has_header' => '0', 'skip_lines' => '1'] as $field => $value) {
            $page->set('settings.reference_is_unique', '1')->set('settings.'.$field, $value)->assertSet('settings.reference_is_unique', '0');
        }
        $page->set('settings.reference_is_unique', '1')->set('settings.encoding', 'ISO-8859-1')->assertSet('settings.reference_is_unique', '1');
    }

    public function test_a_choice_for_a_line_that_cannot_exist_is_refused_not_failed(): void
    {
        $this->send($this->alice, $this->courant, 'releve.csv', self::CSV);
        $page = $this->page($this->alice, DB::table('imports')->value('id'))
            ->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ')->call('preview');

        foreach ([0, -1, 5, 20001, PHP_INT_MAX, 1e30, 1.5, '1', 'x', null, true, [1]] as $position) {
            $page->call('decide', $position, 'skip')->assertOk()->assertHasErrors('import');
        }
        $page->call('decide', 1, ['skip'])->assertOk()->assertHasErrors('import');
        $page->call('decide', 1)->assertOk()->assertHasErrors('import');
        $page->call('decide', 1, 'match:'.Str::uuid())->assertHasErrors('import');
        $page->call('decide', 1, 'anything')->assertHasErrors('import');
        $this->assertSame(0, DB::table('import_rows')->whereNotNull('decision')->count());
    }

    public function test_cancelling_shows_its_consequences_first(): void
    {
        $this->actingAs($this->alice);
        $rent = Transaction::factory()->on($this->courant)->create(['amount_cents' => -70000, 'booked_on' => '2026-02-01', 'label' => 'Loyer']);
        $this->send($this->alice, $this->courant, 'releve.csv', self::CSV);
        $id = DB::table('imports')->value('id');
        $page = $this->page($this->alice, $id)->set('settings.date_format', 'd/m/Y')->set('settings.decimal_separator', ',')->set('settings.thousands_separator', ' ')->call('preview')->call('confirm')->assertHasNoErrors();
        $this->assertSame(4, DB::table('transactions')->count());   // the rent was there; three lines created
        Transaction::query()->where('amount_cents', 250000)->firstOrFail()->update(['label' => 'Salaire de février']);

        // Asking shows what would happen, and does nothing.
        $page->set('confirmingCancellation', true)
            ->assertSee('Annuler cet import : conséquences')
            ->assertSeeHtml('<strong>2</strong> opération(s) créée(s) par cet import iront dans les opérations supprimées')
            ->assertSee('1 opération(s) qui existaient avant')->assertSee('1 opération(s) corrigée(s) à la main')
            ->assertSee('0 opération(s) faisant partie d\'un virement confirmé', false)->assertSee('0 opération(s) retrouvée(s) par un autre import');
        $this->assertSame(4, DB::table('transactions')->whereNull('deleted_at')->count());

        $page->call('cancel')->assertHasNoErrors()->assertSee('Annulé le')->assertSee('2 opération(s) placée(s) dans les opérations supprimées, 1 conservée(s)');
        $this->assertSame(['Loyer', 'Salaire de février'], DB::table('transactions')->whereNull('deleted_at')->orderBy('label')->pluck('label')->all());
        $this->assertSame($rent->id, DB::table('transactions')->where('label', 'Loyer')->value('id'));
        // 1 000,00 - 700,00 + 2 500,00 = 2 800,00.
        $this->assertSame(280000, $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
        Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('Annulé le');
        // Cancelled once.
        $this->page($this->alice, $id)->call('cancel')->assertHasErrors('import');
    }
}
