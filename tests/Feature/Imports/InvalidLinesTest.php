<?php

namespace Tests\Feature\Imports;

use App\Imports\CsvProfile;
use App\Livewire\ImportPage;
use App\Livewire\Imports;
use App\Models\Account;
use App\Models\Household;
use App\Models\Import;
use App\Models\User;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * IMPORT-01: the thousands separator is proposed when the amounts of the file leave no doubt and
 * asked otherwise; lines that cannot be imported are announced, told apart from the lines left out
 * by choice and from the duplicates, and a statement is imported without them only when the user
 * accepts it on the preview shown.
 *
 * The statement is the synthetic one of forty lines on which the defect was seen (UX-00): debit and
 * credit columns, comma decimals, a space between thousands in line 5 (debit 1 900,00) and in line
 * 38 (credit 2 790,00). Every expected amount is read by hand in the file, never taken from the reader.
 */
class InvalidLinesTest extends TestCase
{
    use ReadsImportPages, RefreshDatabase;

    /** The forty lines of the fixture in cents, in the order of the file: a debit is money out. */
    private const CENTS = [
        -514, -804, -1150, -2999, -190000, -481, -15000, -34319, -8880, 2100,
        -607, -14500, -3000, -5310, -1699, -2070, -839, -775, -1000, -1499,
        -799, 900, -6000, 2100, 5075, -1223, -2814, -1299, -1299, -1126,
        7250, -900, -599, -6000, -868, -939, -749, 279000, -665, -555,
    ];

    // The six credits: 21,00 + 9,00 + 21,00 + 50,75 + 72,50 + 2 790,00 = 2 964,25. The thirty-four debits: 3 112,81.
    private const IN = 296425;

    private const OUT = -311281;

    // Without line 38 (2 790,00): 174,25. Without line 5 (1 900,00): 1 212,81.
    private const IN_WITHOUT_INVALID = 17425;

    private const OUT_WITHOUT_INVALID = -121281;

    private User $alice;

    private User $bob;

    private Account $courant;

    protected function setUp(): void
    {
        parent::setUp();
        // The statement is of November 2026: none of its lines is dated after "today".
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
    }

    private static function statement(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/statements/debit-credit-space-thousands.csv'));
    }

    private function draft(?string $content = null, string $name = 'releve-novembre.csv'): string
    {
        $this->actingAs($this->alice);

        return Import::start($this->courant, $name, $content ?? self::statement())->id;
    }

    private function page(string $id, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->alice)->test(ImportPage::class, ['id' => $id]);
    }

    /** Step 2 with what only the user can say — the way this bank writes its debits — then the preview. */
    private function preview(string $id, ?string $thousands = null): Testable
    {
        $page = $this->page($id)->set('settings.debit_sign', 'positive');
        if ($thousands !== null) {
            $page->set('settings.thousands_separator', $thousands);
        }

        return $page->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4');
    }

    private function balance(): ?int
    {
        return $this->courant->balanceOn(CarbonImmutable::parse('2026-12-31'));
    }

    public function test_the_forty_lines_are_read_once_the_proposed_separators_are_validated(): void
    {
        $id = $this->draft();

        // Step 2: both separators are proposed from the amounts of the whole file, for the user to check.
        $page = $this->page($id)->assertSee('Étape 2 sur 4')
            ->assertSet('settings.debit_column', 'Débit')->assertSet('settings.credit_column', 'Crédit')
            ->assertSet('settings.decimal_separator', ',')->assertSet('settings.thousands_separator', ' ')
            ->assertDontSee('D\'après les montants de ce fichier', false)->assertDontSee('ne suffisent pas à proposer');
        // Nothing is read before the user validates the form.
        $this->assertSame(0, DB::table('import_rows')->count());

        $page = $this->preview($id);
        $summary = $page->viewData('summary');
        $this->assertSame([40, ['new' => 40], ['created' => 40], []], [$summary['lines'], $summary['classes'], $summary['outcomes'], $summary['reasons']]);
        $this->assertSame([self::IN, self::OUT, self::IN, self::OUT], [$summary['in'], $summary['out'], $summary['created_in'], $summary['created_out']]);
        $this->assertSame(['2026-11-01', '2026-11-29'], [$summary['from']->toDateString(), $summary['to']->toDateString()]);
        $this->assertSame(self::CENTS, DB::table('import_rows')->orderBy('position')->pluck('amount_cents')->all());
        // No invalid line: nothing to warn of, nothing to accept.
        $page->assertDontSee('ne peuvent pas être importées')->assertDontSee('J\'importe ce relevé sans', false)->assertDontSee('hors lignes invalides');

        $page->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertStringContainsString('Résultat Créées 40 2 964,25 € en entrées · -3 112,81 € en sorties ', self::pageText($page));
        $this->assertStringContainsString(' Ignorées 0 par choix ', self::pageText($page));
        $this->assertStringContainsString(' Invalides 0 jamais importées ', self::pageText($page));
        $this->assertSame(self::CENTS, DB::table('transactions')->join('import_rows', 'import_rows.transaction_id', '=', 'transactions.id')->orderBy('import_rows.position')->pluck('transactions.amount_cents')->all());
        // 1 000,00 + 2 964,25 - 3 112,81 = 851,44.
        $this->assertSame(85144, $this->balance());
        $this->assertSame(' ', json_decode((string) DB::table('imports')->value('settings'), true)['thousands_separator']);
    }

    public function test_lines_that_the_settings_do_not_read_are_announced_and_never_imported_unnoticed(): void
    {
        $id = $this->draft();

        // The defect of UX-00: "no thousands separator" stated for a file that writes "1 900,00" and "2 790,00".
        // What the file shows is said next to the setting, which stays as the user put it.
        $page = $this->page($id)->set('settings.debit_sign', 'positive');
        // Emptied, the field is not filled again in the user's place, and nothing is read without it.
        $page->set('settings.thousands_separator', '')->assertSee('Indiquez-le ci-dessus : il n\'est pas choisi à votre place.', false)
            ->call('preview')->assertHasErrors('settings');
        $this->assertSame(0, DB::table('import_rows')->count());
        $page->set('settings.thousands_separator', 'none')
            ->assertSee('D\'après les montants de ce fichier, le séparateur de milliers est', false)->assertSee('et non celui indiqué ci-dessus')
            ->assertSet('settings.thousands_separator', 'none')
            ->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4');

        // Announced, counted, with the reason, apart from the lines left out by choice and from the duplicates.
        $page->assertSee('2 ligne(s) sur 40 ne peuvent pas être importées')->assertSee('2 ligne(s) — Montant illisible.')
            ->assertSee('Ce ne sont ni des lignes ignorées par choix, ni des doublons')
            ->assertSee('Les totaux et la période ci-dessous ne les comptent pas')->assertSee('hors lignes invalides')
            ->assertSee('vient souvent d\'un réglage de lecture', false)
            ->assertSee('Voir ces lignes')->assertSee('Modifier la lecture du fichier')
            ->assertSee('Pour confirmer, cochez d\'abord la case ci-dessus', false);
        $summary = $page->viewData('summary');
        $this->assertSame([40, ['invalid' => 2, 'new' => 38], ['created' => 38, 'invalid' => 2], ['Montant illisible.' => 2]], [$summary['lines'], collect($summary['classes'])->sortKeys()->all(), collect($summary['outcomes'])->sortKeys()->all(), $summary['reasons']]);
        $this->assertSame([self::IN_WITHOUT_INVALID, self::OUT_WITHOUT_INVALID], [$summary['in'], $summary['out']]);
        // The two amounts are not read another way: nothing is kept of them but what the file says.
        $unread = DB::table('import_rows')->whereNotNull('error')->orderBy('position')->get(['position', 'amount_cents', 'booked_on', 'error'])->map(fn ($row) => (array) $row)->all();
        $this->assertSame([
            ['position' => 5, 'amount_cents' => null, 'booked_on' => null, 'error' => 'Montant illisible.'],
            ['position' => 38, 'amount_cents' => null, 'booked_on' => null, 'error' => 'Montant illisible.'],
        ], $unread);
        $page->call('showAllLines')->assertSee('Dans le fichier : 02/11/2026 · 02/11/2026 · VIR SEPA COMPTE JOINT M OU MME MARTIN · 1 900,00');

        // They are reached in one step.
        $page->set('show', 'invalid');
        $this->assertSame([5, 38], collect($page->viewData('rows')->items())->pluck('position')->all());
        $page->set('show', '');

        // Not accepted: the confirmation is refused — whatever the browser sends — and nothing is written.
        $page->assertSet('withoutInvalid', false)->call('confirm')->assertHasErrors('import')->assertSee('acceptez explicitement');
        $this->assertSame(['draft', 0], [DB::table('imports')->value('status'), DB::table('transactions')->count()]);

        // Back to the settings, straight from the warning: they are as they were, and the file is read again.
        $page->call('remap')->assertSee('Étape 2 sur 4')->assertSet('settings.thousands_separator', 'none')->assertSet('settings.debit_sign', 'positive')
            ->assertSee('D\'après les montants de ce fichier, le séparateur de milliers est', false)
            ->set('settings.thousands_separator', ' ')->assertDontSee('D\'après les montants de ce fichier', false)
            ->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4')->assertDontSee('ne peuvent pas être importées');
        $summary = $page->viewData('summary');
        $this->assertSame([['new' => 40], self::IN, self::OUT], [$summary['classes'], $summary['in'], $summary['out']]);
        $page->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertSame([40, 85144], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_partial_import_is_written_only_when_accepted_and_stays_told_apart_afterwards(): void
    {
        $id = $this->draft();
        $page = $this->preview($id, 'none');

        // The box is there, not ticked; ticked, the thirty-eight valid lines are written and the two others are not.
        $page->assertSee('J\'importe ce relevé sans ses 2 ligne(s) invalide(s)', false)->assertSet('withoutInvalid', false);
        $page->set('withoutInvalid', true)->assertDontSee('Pour confirmer, cochez d\'abord la case ci-dessus', false)
            ->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4')
            ->assertSee('2 ligne(s) sur 40 n\'ont pas été importées')->assertSee('2 ligne(s) — Montant illisible.');
        $this->assertStringContainsString('Résultat Créées 38 174,25 € en entrées · -1 212,81 € en sorties ', self::pageText($page));
        $this->assertStringContainsString(' Ignorées 0 par choix ', self::pageText($page));
        $this->assertStringContainsString(' Invalides 2 jamais importées ', self::pageText($page));
        $this->assertSame(38, DB::table('transactions')->count());
        $this->assertSame(array_values(array_diff_key(self::CENTS, [4 => true, 37 => true])), DB::table('transactions')->join('import_rows', 'import_rows.transaction_id', '=', 'transactions.id')->orderBy('import_rows.position')->pluck('transactions.amount_cents')->all());
        // 1 000,00 + 174,25 - 1 212,81 = -38,56.
        $this->assertSame(-3856, $this->balance());
        $this->assertEquals(['created' => 38, 'invalid' => 2], DB::table('import_rows')->selectRaw('outcome, count(*) as lines')->groupBy('outcome')->pluck('lines', 'outcome')->all());

        // The history keeps them apart: one line created, one left out by choice, two invalid lines, and thirty-six
        // matched — none is a certain duplicate: this statement has no column of operation identifiers.
        $again = $this->draft(name: 'releve-novembre-bis.csv');
        $second = $this->preview($again, 'none');
        // Thirty-eight lines are in the register already; lines 5 and 38 are invalid again.
        $this->assertEquals(['invalid' => 2, 'probable' => 38], $second->viewData('summary')['classes']);
        $second->call('decide', 1, 'create')->call('decide', 2, 'skip')->assertHasNoErrors()->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();
        Livewire::actingAs($this->alice)->test(Imports::class)
            ->assertSee('38 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 0 ignorée(s), 2 invalide(s)')
            ->assertSee('1 créée(s), 36 rapprochée(s), 0 doublon(s) certain(s), 1 ignorée(s), 2 invalide(s)');
        // -38,56 - 5,14 (line 1, created again by choice) = -43,70.
        $this->assertSame(-4370, $this->balance());

        // Cancelling the first import is as it was (R-16): the thirty-six operations the second import found again are
        // kept; the two it did not tie to anything — line 1, created anew, and line 2, left out — go.
        $this->page($id)->set('confirmingCancellation', true)->call('cancel')->assertHasNoErrors();
        $this->assertSame(37, DB::table('transactions')->whereNull('deleted_at')->count());
        // -43,70 + 5,14 + 8,04 = -30,52.
        $this->assertSame(-3052, $this->balance());
    }

    public function test_an_acceptance_holds_for_the_preview_it_was_given_on_only(): void
    {
        $id = $this->draft();
        $page = $this->preview($id, 'none');

        // Ticked, then a line is decided: another preview, asked again.
        $page->set('withoutInvalid', true)->assertSet('withoutInvalid', true)->call('decide', 1, 'skip')->assertSet('withoutInvalid', false);
        $page->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());

        // Ticked, then the draft is changed elsewhere (another window): the confirmation is refused, and asked again.
        $page->set('withoutInvalid', true);
        $this->actingAs($this->alice);
        Import::findOrNotFound($id)->decide(2, 'skip');
        $page->call('confirm')->assertHasErrors('import')->assertSee('a changé depuis l’affichage de cette page')->assertSet('withoutInvalid', false);
        $this->assertSame(0, DB::table('transactions')->count());

        // Ticked, then the file is read again in another window, with the very same settings and to the very same lines:
        // another reading is another preview — refused, and asked again.
        $page->set('withoutInvalid', true);
        $elsewhere = Import::findOrNotFound($id);
        $elsewhere->read(CsvProfile::fromArray($elsewhere->settings));
        $page->call('confirm')->assertHasErrors('import')->assertSee('a changé depuis l’affichage de cette page')->assertSet('withoutInvalid', false);
        $this->assertSame(0, DB::table('transactions')->count());

        // Ticked, then the file is read again — even with the same settings: asked again.
        $page->set('withoutInvalid', true)->call('remap')->assertSet('withoutInvalid', false)
            ->set('withoutInvalid', true)->call('preview')->assertHasNoErrors()->assertSet('withoutInvalid', false);
        $page->call('confirm')->assertHasErrors('import');
        $this->assertSame(['draft', 0], [DB::table('imports')->value('status'), DB::table('transactions')->count()]);

        // Ticked on the preview shown: confirmed.
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertSame(38, DB::table('transactions')->count());
    }

    public function test_a_statement_with_no_valid_line_cannot_be_confirmed(): void
    {
        $id = $this->draft();

        // A date format that reads no line of the file.
        $page = $this->page($id)->set('settings.debit_sign', 'positive')->set('settings.date_format', 'Y-m-d')->call('preview')->assertHasNoErrors();
        $page->assertSee('40 ligne(s) sur 40 ne peuvent pas être importées')->assertSee('40 ligne(s) — Date illisible.')
            ->assertSee('Aucune ligne de ce relevé ne peut être importée')->assertDontSee('J\'importe ce relevé sans', false);

        // Whatever the browser sends.
        $page->call('confirm')->assertHasErrors('import');
        $page->set('withoutInvalid', true)->call('confirm')->assertHasErrors('import')->assertSee('il n’y a rien à confirmer');
        $this->assertSame(['draft', 0, 100000], [DB::table('imports')->value('status'), DB::table('transactions')->count(), $this->balance()]);
        $this->assertNotNull(DB::table('imports')->value('source'));

        // The file is still there to be read otherwise.
        $page->call('remap')->set('settings.date_format', 'd/m/Y')->call('preview')->assertHasNoErrors()->assertDontSee('ne peuvent pas être importées');
        $this->assertSame(['new' => 40], $page->viewData('summary')['classes']);
    }

    public function test_the_messages_of_an_import_are_said_by_a_pictogram_and_by_words(): void
    {
        // UX-01: what IMPORT-01 announces is written with the messages of the design system (DESIGN.md §5.3) — the
        // same words and the same announcements, and a pictogram that says the state besides the colour.
        $page = $this->page($this->draft())->set('settings.debit_sign', 'positive');

        // No line can be read: a refusal, which interrupts, where the box to tick would have been.
        $page->set('settings.date_format', 'Y-m-d')->call('preview')->assertHasNoErrors();
        $this->assertSame(1, $this->found($page, '//div[@class="msg error"][@role="alert"][svg]/div[contains(., "Aucune ligne de ce relevé ne peut être importée")]'));

        // The separator the file shows against the one stated: pointed out, announced without interrupting.
        $page->call('remap')->set('settings.date_format', 'd/m/Y')->set('settings.thousands_separator', 'none');
        $this->assertSame(1, $this->found($page, '//div[@class="msg info"][@role="status"][svg]/div[contains(., "et non celui indiqué ci-dessus")]'));

        // Two lines cannot be imported: a warning with its reasons and its two ways out; its first sentence
        // interrupts as long as nothing is written.
        $page->call('preview')->assertHasNoErrors();
        $warning = '//div[@class="msg warning"][not(@role)][svg]/div';
        $this->assertSame(1, $this->found($page, $warning.'[p[1][@role="alert"]/strong[contains(., "2 ligne(s) sur 40 ne peuvent pas être importées")]]'
            .'[ul/li[contains(., "Montant illisible")]][.//a[contains(., "Voir ces lignes")]][.//button[contains(., "Modifier la lecture du fichier")]]'));
        // Nothing else interrupts on that page.
        $this->assertSame(1, $this->found($page, '//*[@role="alert"][normalize-space() != ""]'));

        // Accepted and confirmed: the report keeps the warning, which interrupts no more.
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertSame(1, $this->found($page, $warning.'[p[1][not(@role)]/strong[contains(., "2 ligne(s) sur 40 n\'ont pas été importées")]]'
            .'[ul/li[contains(., "Montant illisible")]][.//a[contains(., "Voir ces lignes")]]'));
    }

    /** How many elements of the page as it is shown answer to a path. */
    private function found(Testable $page, string $path): int
    {
        // libxml knows nothing of the elements of HTML 5: what it says of them says nothing of the page.
        libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        libxml_clear_errors();

        return (new DOMXPath($document))->query($path)->length;
    }

    public function test_separators_that_the_amounts_leave_in_doubt_are_asked_never_assumed(): void
    {
        // "1.234": one thousand two hundred and thirty-four, or an amount with three decimals? The file does not say.
        $id = $this->draft("Date;Libellé;Montant\r\n13/02/2026;ACHAT UN;1.234\r\n14/02/2026;ACHAT DEUX;5.678\r\n", 'doute.csv');

        $page = $this->page($id)->assertSet('settings.date_format', 'd/m/Y')
            ->assertSet('settings.decimal_separator', '')->assertSet('settings.thousands_separator', '')
            ->assertSee('ne suffisent pas à proposer le séparateur de milliers');
        // Nothing is read until both are stated — "none" is a choice like another, never the default.
        $page->set('settings.decimal_separator', ',')->call('preview')->assertHasErrors('settings')->assertSee('Indiquez le séparateur de milliers');
        $this->assertSame(0, DB::table('import_rows')->count());

        // Stated as thousands: read as such, exactly.
        $page->set('settings.thousands_separator', '.')->call('preview')->assertHasNoErrors();
        $this->assertSame([123400, 567800], DB::table('import_rows')->orderBy('position')->pluck('amount_cents')->all());

        // The doubt may come late in a file: sixty amounts written "12,50", then one "1,234.56". Neither separator is
        // proposed — not even the decimal one that the first lines show.
        $lateId = $this->draft("Date;Libellé;Montant\r\n".str_repeat("13/02/2026;ACHAT;-12,50\r\n", 60)."14/02/2026;ACHAT;1,234.56\r\n", 'doute-tardif.csv');
        $late = $this->page($lateId)->assertSet('settings.amount_column', 'Montant')->assertSet('settings.date_format', 'd/m/Y')
            ->assertSet('settings.decimal_separator', '')->assertSet('settings.thousands_separator', '')
            ->assertSee('ne suffisent pas à proposer le séparateur de milliers');
        $late->call('preview')->assertHasErrors('settings');
        $this->assertSame(0, DB::table('import_rows')->where('import_id', $lateId)->count());

        // Stated as decimals: three decimals are refused, never rounded — and the statement has then no valid line.
        $page->call('remap')->set('settings.decimal_separator', '.')->set('settings.thousands_separator', 'none')->call('preview')->assertHasNoErrors()
            ->assertSee('2 ligne(s) sur 2 ne peuvent pas être importées')->assertSee('2 ligne(s) — Montant illisible.');
        $this->assertSame([null, null], DB::table('import_rows')->orderBy('position')->pluck('amount_cents')->all());
        $page->set('withoutInvalid', true)->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_a_saved_profile_is_used_as_saved_and_never_rewritten_by_a_proposal(): void
    {
        // A profile saved when "no thousands separator" was the value put by default.
        $settings = [
            'delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => true, 'skip_lines' => 0, 'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => '',
            'date_column' => 'Date opération', 'label_columns' => ['Libellé'], 'amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit',
            'invert_sign' => false, 'reference_column' => null, 'debit_sign' => 'positive', 'reference_is_unique' => false,
        ];
        $saved = now()->subMonth()->startOfSecond();
        DB::table('import_profiles')->insert(['user_id' => $this->alice->id, 'name' => 'Banque Exemple', 'settings' => json_encode($settings), 'created_at' => $saved, 'updated_at' => $saved]);
        $profile = fn (): array => [json_decode((string) DB::table('import_profiles')->value('settings'), true), (string) DB::table('import_profiles')->value('updated_at'), DB::table('import_profiles')->count()];
        $before = $profile();

        // Chosen: its settings fill the form as they are; what the file shows is said, not applied.
        $id = $this->draft();
        $page = $this->page($id)->assertSet('settings.thousands_separator', ' ')
            ->set('profileId', (string) DB::table('import_profiles')->value('id'))
            ->assertSet('settings.thousands_separator', 'none')->assertSet('settings.debit_sign', 'positive')
            ->assertSee('D\'après les montants de ce fichier, le séparateur de milliers est', false);
        $page->call('preview')->assertHasNoErrors()->assertSee('2 ligne(s) sur 40 ne peuvent pas être importées');
        $this->assertSame('', json_decode((string) DB::table('imports')->value('settings'), true)['thousands_separator']);

        // Corrected for this reading, without asking to save: the profile is not touched.
        $page->call('remap')->assertSet('settings.thousands_separator', 'none')->set('settings.thousands_separator', ' ')->call('preview')->assertHasNoErrors();
        $this->assertSame(['new' => 40], $page->viewData('summary')['classes']);
        $this->assertSame($before, $profile());
        $this->assertSame(' ', json_decode((string) DB::table('imports')->value('settings'), true)['thousands_separator']);

        // Saved again on the user's request, and then only: the profile holds what the user validated.
        $page->call('remap')->set('saveProfile', true)->set('profileName', 'Banque Exemple')->call('preview')->assertHasNoErrors();
        $this->assertSame([' ', 1], [$profile()[0]['thousands_separator'], $profile()[2]]);
    }

    public function test_a_file_that_writes_no_thousands_separator_says_nothing_against_a_setting(): void
    {
        // No amount of this file reaches a thousand: it is read the same whatever the thousands separator.
        $id = $this->draft("Date;Libellé;Montant\r\n02/11/2026;PRLV LOYER NOVEMBRE;-700,00\r\n03/11/2026;CB LIBRAIRIE MARTIN;-23,50\r\n", 'petit-releve.csv');
        // The profile of this bank says "space", rightly: its statements write "2 790,00" when an amount is that large.
        $settings = [
            'delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => true, 'skip_lines' => 0, 'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => ' ',
            'date_column' => 'Date', 'label_columns' => ['Libellé'], 'amount_column' => 'Montant', 'debit_column' => null, 'credit_column' => null,
            'invert_sign' => false, 'reference_column' => null, 'debit_sign' => null, 'reference_is_unique' => false,
        ];
        DB::table('import_profiles')->insert(['user_id' => $this->alice->id, 'name' => 'Banque Exemple', 'settings' => json_encode($settings), 'created_at' => now(), 'updated_at' => now()]);

        // Without a profile, "none" is proposed: every amount is read without one.
        $page = $this->page($id)->assertSet('settings.decimal_separator', ',')->assertSet('settings.thousands_separator', 'none')
            ->assertDontSee('D\'après les montants de ce fichier', false)->assertDontSee('ne suffisent pas à proposer');
        // With the profile, "space" stays, and nothing is said against it — here, or back from the preview.
        $page->set('profileId', (string) DB::table('import_profiles')->value('id'))->assertSet('settings.thousands_separator', ' ')
            ->assertDontSee('D\'après les montants de ce fichier', false);
        $page->call('preview')->assertHasNoErrors()->assertSee('Étape 3 sur 4')->assertDontSee('ne peuvent pas être importées');
        $this->assertSame([-70000, -2350], DB::table('import_rows')->orderBy('position')->pluck('amount_cents')->all());
        $page->call('remap')->assertSet('settings.thousands_separator', ' ')->assertDontSee('D\'après les montants de ce fichier', false);
        $this->assertSame(' ', json_decode((string) DB::table('import_profiles')->value('settings'), true)['thousands_separator']);
    }

    public function test_an_ofx_statement_is_read_as_before_and_its_invalid_lines_are_announced_too(): void
    {
        $ofx = (string) file_get_contents(base_path('tests/Fixtures/statements/statement-sgml.ofx'));

        // The fixture as it is: twelve lines, none invalid — nothing new is shown or asked.
        $page = $this->page($this->draft($ofx, 'releve.ofx'))->assertSee('Étape 3 sur 4')->assertDontSee('ne peuvent pas être importées')->assertDontSee('J\'importe ce relevé sans', false);
        $this->assertSame(['new' => 12], $page->viewData('summary')['classes']);
        $page->call('confirm')->assertHasNoErrors();
        // As in ImportPagesTest: 1 000,00 + 1 193,88 = 2 193,88 at the end of May.
        $this->assertSame([12, 219388], [DB::table('transactions')->count(), $this->courant->balanceOn(CarbonImmutable::parse('2026-05-31'))]);

        // One amount written with a space, which OFX does not allow: -18,40 becomes unreadable, and is not imported unnoticed.
        $broken = str_replace('<TRNAMT>-18.40', '<TRNAMT>-1 8.40', $ofx, $replaced);
        $this->assertSame(1, $replaced);
        $other = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Autre compte']);
        $this->actingAs($this->alice);
        $id = Import::start($other, 'releve-abime.ofx', $broken)->id;
        $page = $this->page($id)->assertSee('1 ligne(s) sur 12 ne peuvent pas être importées')->assertSee('1 ligne(s) — Montant illisible.')
            // An OFX file has no reading settings to go back to.
            ->assertDontSee('Modifier la lecture du fichier')->assertDontSee('vient souvent d\'un réglage de lecture', false);
        $page->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->where('account_id', $other->id)->count());
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();
        // 1 193,88 + 18,40 = 1 212,28: the eleven other operations, exactly.
        $this->assertSame([11, 121228], [DB::table('transactions')->where('account_id', $other->id)->count(), $other->balanceOn(CarbonImmutable::parse('2026-05-31'))]);
    }

    public function test_the_invalid_lines_of_an_import_are_told_to_those_who_see_its_account_only(): void
    {
        $carol = User::factory()->inHousehold(Household::factory()->create())->create(['name' => 'Carol Durand']);
        $joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);

        // Two statements imported without their two invalid lines: one into Alice's own account, one into the joint account.
        $own = $this->draft();
        $this->preview($own, 'none')->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();
        $this->actingAs($this->alice);
        $shared = Import::start($joint, 'releve-joint.csv', self::statement())->id;
        $this->preview($shared, 'none')->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors();

        // Alice reads both: the report with its warning and its reasons, the history with its counts.
        $this->page($own)->assertSee('2 ligne(s) sur 40 n\'ont pas été importées')->assertSee('2 ligne(s) — Montant illisible.');
        Livewire::actingAs($this->alice)->test(Imports::class)->assertSee('releve-novembre.csv')->assertSee('releve-joint.csv')
            ->assertSee('38 créée(s), 0 rapprochée(s), 0 doublon(s) certain(s), 0 ignorée(s), 2 invalide(s)');

        // Bob, of the same household, reads the import of the joint account — and nothing of the one of Alice's own account.
        $this->page($shared, $this->bob)->assertSee('2 ligne(s) sur 40 n\'ont pas été importées')->assertSee('2 ligne(s) — Montant illisible.');
        $this->page($own, $this->bob)->assertNotFound();
        Livewire::actingAs($this->bob)->test(Imports::class)->assertSee('releve-joint.csv')->assertSee('2 invalide(s)')->assertDontSee('releve-novembre.csv');
        $this->assertSame(1, substr_count(Livewire::actingAs($this->bob)->test(Imports::class)->html(), 'invalide(s)'));

        // Carol, of another household, reads neither: no report, no line of the history, no count, no reason.
        $this->page($own, $carol)->assertNotFound();
        $this->page($shared, $carol)->assertNotFound();
        Livewire::actingAs($carol)->test(Imports::class)->assertDontSee('releve-novembre.csv')->assertDontSee('releve-joint.csv')
            ->assertDontSee('invalide(s)')->assertDontSee('Montant illisible');
    }
}
