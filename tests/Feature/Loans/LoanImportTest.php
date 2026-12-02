<?php

namespace Tests\Feature\Loans;

use App\Imports\UnreadableStatement;
use App\Loans\ScheduleImport;
use App\Models\Loan;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * The schedule of a lender imported from a CSV file (DF-031, AD-022): read exactly as a person says
 * it is written, shown before anything is written — with what blocks and what does not add up —,
 * then put in the place of the schedule of the loan. Payments already set against instalments stay
 * with the instalments due nearest; no instalment becomes a line of the register; the file is not kept.
 *
 * The files are made up from the schedule of LoanCase, written as a lender would: with an insurance
 * of 12,50, what is left to repay and the total of each instalment.
 */
class LoanImportTest extends LoanCase
{
    private const SETTINGS = [
        'delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => '1', 'skip_lines' => '0', 'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => '',
        'date' => 'Date', 'principal' => 'Capital amorti', 'interest' => 'Intérêts', 'insurance' => 'Assurance', 'fees' => 'Frais', 'balance' => 'Capital restant dû', 'total' => 'Total',
    ];

    private const HEADER = 'Date;Capital amorti;Intérêts;Assurance;Frais;Capital restant dû;Total';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileUploadConfiguration::disk());
    }

    /** Cents as a lender's file writes them: "8144,00" is not rounded, it is 814400 cents written out. */
    private static function written(int $cents): string
    {
        return intdiv($cents, 100).','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * The file of the lender for the loan of LoanCase: the instalments asked for, each due on a day of its month.
     *
     * @param  list<int>  $numbers
     */
    private function file(array $numbers, string $day = '05', int $insurance = 1250): string
    {
        $lines = [self::HEADER];
        foreach ($numbers as $number) {
            [$principal, $interest, $left] = self::SCHEDULE[$number];
            $due = CarbonImmutable::parse(self::DUE[$number]);
            $lines[] = implode(';', [$day.$due->format('/m/Y'), self::written($principal), self::written($interest), self::written($insurance), '0,00', self::written($left), self::written($principal + $interest + $insurance)]);
        }

        return implode("\n", $lines)."\n";
    }

    private function upload(string $content, string $name = 'echeancier.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    public function test_a_file_is_read_exactly_as_it_is_said_to_be_written(): void
    {
        $loan = $this->loan();
        $file = $this->file(range(1, 12));

        // What the file seems to be: a help to fill the form in. Every date being a 5th, day and month cannot be told
        // apart: the format is left to the person, day first by default.
        $this->assertSame(self::SETTINGS, ScheduleImport::suggest($file));
        $this->assertSame(['Date', 'Capital amorti', 'Intérêts', 'Assurance', 'Frais', 'Capital restant dû', 'Total'], ScheduleImport::columns($file, self::SETTINGS));

        $read = ScheduleImport::read($file, self::SETTINGS, $loan);
        $this->assertSame([12, 0, []], [count($read['rows']), $read['blocking'], $read['warnings']]);
        $this->assertSame(
            ['position' => 1, 'due_on' => '2026-02-05', 'principal' => 81440, 'interest' => 4167, 'insurance' => 1250, 'fees' => 0, 'balance' => 918560, 'total' => 86857, 'errors' => [], 'warnings' => []],
            $read['rows'][0],
        );
        $this->assertSame(['position' => 12, 'due_on' => '2027-01-05', 'principal' => 85257, 'interest' => 355, 'insurance' => 1250, 'fees' => 0, 'balance' => 0, 'total' => 86862, 'errors' => [], 'warnings' => []], $read['rows'][11]);

        // With the three columns needed only, written otherwise: tabs, ISO dates, a point for the cents, a space for thousands.
        $bare = "2026-02-05\t5 000.00\t41.67\n2026-03-05\t5 000.00\t20.83\n";
        $settings = ['delimiter' => "\t", 'has_header' => '0', 'date_format' => 'Y-m-d', 'decimal_separator' => '.', 'thousands_separator' => ' ', 'date' => '1', 'principal' => '2', 'interest' => '3', 'insurance' => '', 'fees' => '', 'balance' => '', 'total' => ''] + self::SETTINGS;
        $read = ScheduleImport::read($bare, $settings, $loan);
        // What is left is then plain subtraction: 10 000,00 − 5 000,00, then nothing. Two instalments for the twelve of the loan: signalled.
        $this->assertSame([[500000, 4167, 0, 0, 500000, null], [500000, 2083, 0, 0, 0, null]], array_map(fn (array $row) => [$row['principal'], $row['interest'], $row['insurance'], $row['fees'], $row['balance'], $row['total']], $read['rows']));
        $this->assertSame([0, ['Le fichier compte 2 échéance(s) ; la durée déclarée du crédit en compte 12.']], [$read['blocking'], $read['warnings']]);
        // Reading writes nothing.
        $this->assertSame($this->reference(), $this->schedule($loan));
    }

    public function test_what_cannot_be_read_blocks_and_what_does_not_add_up_is_signalled(): void
    {
        $loan = $this->loan();
        $file = implode("\n", [
            self::HEADER,
            '05/02/2026;814,40;41,67;12,50;0,00;9185,60;868,57',     // 1: as it should be
            '2026-03-05;817,80;38,27;12,50;0,00;8367,80;868,57',     // 2: a day not written as stated
            ';821,20;34,87;12,50;0,00;7546,60;868,57',               // 3: no day
            '05/05/2026;824,633;31,44;12,50;0,00;6721,97;868,57',    // 4: a third decimal is never rounded
            '05/06/2026;-828,06;28,01;12,50;0,00;5893,91;868,57',    // 5: a negative part
            '05/07/2026;;24,56;12,50;0,00;5062,40;868,57',           // 6: no principal
            '04/02/2026;834,98;21,09;;;;',                            // 7: a day before the one of the last line that reads
            '05/09/2026;838,46;abc;12,50;0,00;;868,57',              // 8: interest that is no amount
            '05/10/2026;100000000000,01;14,12;;;;',                  // 9: more than a loan holds
            '31/02/2026;845,46;10,61;;;;',                           // 10: a day that does not exist
        ])."\n";
        $read = ScheduleImport::read($file, self::SETTINGS, $loan);
        $this->assertSame([10, 9], [count($read['rows']), $read['blocking']]);
        $this->assertSame([
            1 => [],
            2 => ['Date illisible.'],
            3 => ['Date absente.'],
            4 => ['Capital amorti : montant illisible.'],
            5 => ['Capital amorti : montant négatif.'],
            6 => ['Capital amorti : montant absent.'],
            7 => ['Date antérieure à celle de la ligne précédente.'],
            8 => ['Intérêts : montant illisible.'],
            9 => ['Capital amorti : montant trop grand.'],
            10 => ['Date illisible.'],
        ], array_combine(range(1, 10), array_column($read['rows'], 'errors')));
        // Nothing of an unreadable amount is kept; whole-file checks wait until every line is read.
        $this->assertSame([null, []], [$read['rows'][3]['principal'], $read['warnings']]);

        // Every line reads, and three things do not add up: a total, what is left, and the file as a whole.
        $file = implode("\n", [
            self::HEADER,
            '05/02/2026;814,40;41,67;12,50;0,00;9185,60;868,57',
            '05/03/2026;817,80;38,27;12,50;0,00;8367,80;870,00',     // 817,80 + 38,27 + 12,50 = 868,57, not 870,00
            '05/04/2026;821,20;34,87;12,50;0,00;7500,00;868,57',     // 8 367,80 − 821,20 = 7 546,60, not 7 500,00
            '05/04/2026;824,63;31,44;12,50;5,00;6675,37;873,57',     // the same day as the line above is allowed; 7 500,00 − 824,63 = 6 675,37
        ])."\n";
        $read = ScheduleImport::read($file, self::SETTINGS, $loan);
        $this->assertSame(0, $read['blocking']);
        $this->assertSame([[], ['Total différent de la somme des parts ('.$this->euros('868,57').').'], ['Capital restant dû différent du précédent moins le capital amorti ('.$this->euros('7 546,60').').'], []], array_column($read['rows'], 'warnings'));
        // The figure of the lender is followed as it is: 7 500,00 left after the third, and the fourth is checked against it.
        $this->assertSame([918560, 836780, 750000, 667537], array_column($read['rows'], 'balance'));
        // 814,40 + 817,80 + 821,20 + 824,63 = 3 278,03 for 10 000,00 borrowed; four instalments for twelve.
        $this->assertSame([
            'La somme des capitaux amortis ('.$this->euros('3 278,03').') diffère du capital emprunté ('.$this->euros('10 000,00').').',
            'Le fichier compte 4 échéance(s) ; la durée déclarée du crédit en compte 12.',
        ], $read['warnings']);

        // A file that cannot be a schedule, or settings that cannot read it, are refused whole, in words.
        $refused = [
            'Indiquez la colonne « Intérêts ».' => [$file, ['interest' => '']],
            'La colonne choisie pour « Capital amorti » est absente du fichier, ou déjà choisie pour autre chose.' => [$file, ['principal' => 'Montant']],
            'La colonne choisie pour « Intérêts » est absente du fichier, ou déjà choisie pour autre chose.' => [$file, ['interest' => 'Capital amorti']],
            'vérifiez le format des dates et les séparateurs des montants' => [$file, ['decimal_separator' => ',', 'thousands_separator' => ',']],
            'Ces réglages ne permettent pas de lire le fichier' => [$file, ['delimiter' => '|']],
            'Ce fichier contient plus de 1000 lignes' => [self::HEADER."\n".str_repeat("05/02/2026;1,00;0,00;;;;\n", 1001), []],
            'Le fichier est vide.' => ["\n\n", []],
        ];
        foreach ($refused as $message => [$content, $changes]) {
            try {
                ScheduleImport::read($content, $changes + self::SETTINGS, $loan);
                $this->fail("Accepted: {$message}");
            } catch (UnreadableStatement $refusal) {
                $this->assertStringContainsString($message, $refusal->getMessage());
            }
        }
        // A thousand lines are read.
        $this->assertCount(1000, ScheduleImport::read(self::HEADER."\n".str_repeat("05/02/2026;1,00;0,00;;;;\n", 1000), self::SETTINGS, $loan)['rows']);
    }

    public function test_the_schedule_of_the_lender_is_previewed_then_takes_the_place_of_the_one_worked_out(): void
    {
        $loan = $this->loan();
        $register = $this->register();
        $page = $this->page($this->alice, ['detail' => $loan->id])
            ->assertSee('Importer un fichier CSV')
            ->set('file', $this->upload($this->file(range(1, 12))))
            // Step 2: how to read it, proposed from the file and left to the person.
            ->assertHasNoErrors()->assertSet('step', 'columns')->assertSet('settings', self::SETTINGS)
            ->assertSee('Lecture du fichier')->assertSee('Capital restant dû (facultatif)');
        $this->assertSame($this->reference(), $this->schedule($loan));
        // A way of reading that cannot cut the file into columns is said at once, and forgotten once put right.
        $page->set('settings.delimiter', '|')->assertHasErrors('settings')->assertSee('Ces réglages ne permettent pas de lire le fichier.')
            ->set('settings.delimiter', ';')->assertHasNoErrors()->assertSee('Capital restant dû (facultatif)');

        // Step 3: what was read, and nothing written yet.
        $page->call('preview')->assertHasNoErrors()->assertSet('step', 'preview')
            ->assertSee('Prévisualisation — 12 ligne(s) lue(s)')->assertSee('Toutes les lignes se lisent.')
            ->assertSeeInOrder(['05/02/2026', $this->euros('814,40'), $this->euros('41,67'), $this->euros('12,50'), $this->euros('0,00'), $this->euros('868,57'), $this->euros('9 185,60')])
            ->assertDontSee('Bloquant')->assertDontSee('Incohérence');
        $this->assertSame($this->reference(), $this->schedule($loan));

        // Step 4: confirmed. The twelve instalments are those of the file — its insurance, its figures —, and say so.
        $page->call('confirmImport')->assertHasNoErrors()->assertSet('step', '')->assertSet('file', null)
            ->assertSee('Échéancier du prêteur importé : 12 échéance(s). Aucune opération n’est créée, et le fichier n’est pas conservé.')
            ->assertSee('fournie par le prêteur')->assertDontSee('calculée (estimation)')
            ->assertSee('échéancier importé : 12 échéance(s) ; 0 paiement(s) conservé(s), 0 détaché(s), par Alice Martin');
        $expected = $this->reference(insurance: 1250);
        $this->assertSame(array_map(fn (array $row) => [...array_slice($row, 0, 6), 'imported'], $expected), $this->schedule($loan));
        // Neither the file nor the note Livewire keeps beside it is left; and no line was made.
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        $this->assertSame([$register, 0], [$this->register(), DB::table('transactions')->count()]);
        // Given up before the end, an import leaves nothing either — nor does a file another one takes the place of.
        $page->set('file', $this->upload($this->file([1, 2])))->assertSet('step', 'columns')->set('file', $this->upload($this->file([1, 2, 3])))->assertSet('step', 'columns');
        $this->assertCount(2, FileUploadConfiguration::storage()->allFiles(), 'One file being imported, and the note Livewire keeps beside it.');
        $page->call('cancelImport')->assertSet('step', '')->assertSet('file', null);
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        $this->assertCount(12, $this->schedule($loan));
    }

    public function test_the_page_says_where_the_instalments_come_from_once_the_schedule_is_the_lenders(): void
    {
        $loan = $this->loan();
        // Worked out here: the instalment of the terms describes the schedule, and what is planned is an estimate.
        $page = $this->page($this->alice, ['detail' => $loan->id])
            ->assertSeeInOrder(['Échéance hors assurance : ', $this->euros('856,07'), '(calculée : une estimation)'])
            ->assertSeeInOrder(['Prévu sur tout l\'échéancier', '12 échéance(s) — estimation'], false)
            ->assertDontSee('retenue pour un recalcul')->assertDontSee('ne la suit pas');

        // The schedule of the lender takes its place: twelve instalments, with an insurance of 12,50 the terms do not hold.
        $page->set('file', $this->upload($this->file(range(1, 12))))->call('preview')->call('confirmImport')->assertHasNoErrors()
            // The instalment of the terms no longer describes the table: it is the one a recalculation would use, and says so.
            ->assertSeeInOrder(['Échéance hors assurance retenue pour un recalcul : ', $this->euros('856,07'), '(calculée : une estimation)',
                'L\'échéancier ci-dessous ne la suit pas : ses échéances sont fournies par le prêteur ou corrigées à la main, et suivies telles quelles.'], false)
            ->assertDontSee('Échéance hors assurance : ')
            // What is planned is what the lender gave: 272,89 of interest and 12 × 12,50 = 150,00 of insurance — no estimate of ours.
            ->assertSeeInOrder(['Prévu sur tout l\'échéancier', '12 échéance(s) — fournie(s) par le prêteur', $this->euros('10 000,00'), $this->euros('272,89'), $this->euros('150,00'), $this->euros('0,00'), $this->euros('422,89')], false)
            ->assertDontSee('12 échéance(s) — estimation');

        // The last instalment corrected by hand — 3,60 of interest instead of 3,55 —: given by the lender, or corrected.
        $loan->correct($this->instalment($loan, 12), CarbonImmutable::parse('2027-01-05'), 85257, 360, 1250, 0);
        $this->page($this->alice, ['detail' => $loan->id])
            ->assertSeeInOrder(['Prévu sur tout l\'échéancier', '12 échéance(s) — fournie(s) par le prêteur ou corrigée(s) à la main'], false)
            ->assertSee('Échéance hors assurance retenue pour un recalcul : ');

        // The rest recalculated after the fifth instalment: seven instalments are worked out again, and said to be estimates
        // among the twelve; the instalment of the terms describes them.
        $loan->recalculate($this->instalment($loan, 5));
        $this->assertSame(['imported' => 5, 'computed' => 7], array_count_values(array_column($this->schedule($loan), 6)));
        $this->page($this->alice, ['detail' => $loan->id])
            ->assertSeeInOrder(['Échéance hors assurance : ', $this->euros('856,07'), '(calculée : une estimation)'])
            ->assertSeeInOrder(['Prévu sur tout l\'échéancier', '12 échéance(s), dont 7 calculée(s) (estimation)'], false)
            ->assertDontSee('retenue pour un recalcul')->assertDontSee('12 échéance(s) — ');

        // A loan repaid at once, whose only instalment is corrected by hand: said as such.
        $single = $this->loan(null, ['name' => 'Prêt relais', 'instalments' => 1]);
        $single->correct($this->instalment($single, 1), CarbonImmutable::parse('2026-02-05'), 1000000, 4200, 0, 0);
        $this->page($this->alice, ['detail' => $single->id])->assertSeeInOrder(['Prêt relais — chiffres et échéancier', 'Prévu sur tout l\'échéancier', '1 échéance(s) — corrigée(s) à la main'], false);
    }

    public function test_nothing_is_imported_while_a_line_blocks_or_before_it_was_seen(): void
    {
        $loan = $this->loan();
        $broken = str_replace('05/04/2026;821,20', '05/04/2026;821,2x', $this->file(range(1, 12)));
        $page = $this->page($this->alice, ['detail' => $loan->id])->set('file', $this->upload($broken))->call('preview')
            ->assertSee('1 ligne(s) bloquante(s)')->assertSee('Bloquant : Capital amorti : montant illisible.');
        $page->call('confirmImport')->assertHasErrors('settings')->assertSee('1 ligne(s) ne peuvent pas être lues : rien n’est importé');
        $this->assertSame($this->reference(), $this->schedule($loan));
        // Read otherwise without looking again: the confirmation shows the preview first, and imports nothing.
        $page->call('cancelImport')->set('file', $this->upload($this->file(range(1, 12))))->call('preview')->assertSet('step', 'preview')
            ->set('settings.insurance', '')
            ->call('confirmImport')->assertHasErrors('settings')->assertSee('Les réglages ont changé depuis la prévisualisation');
        $this->assertSame($this->reference(), $this->schedule($loan));
        // Seen as it will be read — without the insurance —, then confirmed.
        $page->call('confirmImport')->assertHasNoErrors();
        $this->assertSame(array_map(fn (array $row) => [...array_slice($row, 0, 6), 'imported'], $this->reference()), $this->schedule($loan));

        // Step by step, and in no other order: nothing to preview or to confirm without a file; a column that is not in the file.
        $fresh = $this->page($this->alice, ['detail' => $loan->id]);
        $fresh->call('preview')->assertNotFound();
        $this->page($this->alice, ['detail' => $loan->id])->call('confirmImport')->assertNotFound();
        $this->page($this->alice, ['detail' => $loan->id])->set('file', $this->upload($this->file([1, 2])))->call('confirmImport')->assertNotFound();
        $this->page($this->alice, ['detail' => $loan->id])->set('file', $this->upload($this->file([1, 2])))->set('settings.principal', 'Montant')->call('preview')
            ->assertHasErrors('settings')->assertSet('step', 'columns')->assertSee('La colonne choisie pour « Capital amorti » est absente du fichier');
        // What is no text file, an empty file or one too large is refused at once, and not kept; without a loan open, a file is nobody's.
        Storage::fake(FileUploadConfiguration::disk());
        foreach ([$this->upload("PK\x03\x04\x00\x00\x08\x00", 'echeancier.xlsx'), $this->upload('', 'vide.csv'), UploadedFile::fake()->create('gros.csv', 6000)] as $file) {
            $this->page($this->alice, ['detail' => $loan->id])->set('file', $file)->assertHasErrors('file')->assertSet('step', '')->assertSet('file', null);
        }
        $this->page($this->alice)->set('file', $this->upload($this->file([1, 2])))->assertNotFound();
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_payments_already_set_stay_with_the_instalment_due_nearest(): void
    {
        $loan = $this->loan();
        $paid = [];
        foreach ([1 => '2026-02-05', 2 => '2026-03-05', 3 => '2026-04-07'] as $number => $on) {
            $loan->match($this->instalment($loan, $number), $paid[$number] = $this->line($this->courant, $on, -85607));
        }
        $register = $this->register();
        $matchedAt = $this->instalment($loan, 2)->matched_at;
        $this->travel(3)->days();

        // The lender's schedule starts in March, on the 10th of each month: no instalment within 15 days of the 5th of February.
        $page = $this->page($this->alice, ['detail' => $loan->id])->set('file', $this->upload($this->file(range(2, 12), day: '10', insurance: 0)))
            ->set('settings.date_format', 'd/m/Y')->call('preview')
            // 10 000,00 − 817,80 is not the 8 367,80 the first line says is left; eleven instalments for twelve; 9 185,60 of principal for 10 000,00.
            ->assertSee('Incohérence : Capital restant dû différent du précédent moins le capital amorti ('.$this->euros('9 182,20').').')
            ->assertSee('Incohérence signalée : La somme des capitaux amortis ('.$this->euros('9 185,60').') diffère du capital emprunté ('.$this->euros('10 000,00').').')
            ->assertSee('Incohérence signalée : Le fichier compte 11 échéance(s) ; la durée déclarée du crédit en compte 12.')
            ->call('confirmImport')->assertHasNoErrors()
            ->assertSee('2 paiement(s) déjà rapproché(s) conservé(s) sur l’échéance de date la plus proche.')
            ->assertSee('Détaché(s), faute d’échéance à 15 jours près : le paiement de l’ancienne échéance n° 1 du 05/02/2026 — à rapprocher de nouveau.');

        $schedule = $this->schedule($loan);
        $this->assertSame([11, ['2026-03-10', 81780, 3827, 0, 0, 836780, 'imported'], ['2027-01-10', 85257, 355, 0, 0, 0, 'imported']], [count($schedule), $schedule[1], $schedule[11]]);
        // The payments of March and April follow to the instalments of the 10th of March and of April, with who set them and when.
        $first = $this->instalment($loan, 1);
        $this->assertSame([$paid[2]->id, $this->alice->id, $matchedAt?->toDateTimeString()], [$first->transaction_id, $first->matched_by, $first->matched_at?->toDateTimeString()]);
        $this->assertSame([$paid[3]->id, null], [$this->instalment($loan, 2)->transaction_id, $this->instalment($loan, 3)->transaction_id]);
        $this->assertSame(['paid', 'paid', 'unmatched', 'unmatched', 'planned'], array_slice($this->states($loan), 0, 5));
        // The payment of February pays nothing any more: it is a line of the register as before, free to be set again.
        $this->assertSame(81780 + 82120, $this->figures($loan)['confirmed']['principal']);
        $this->assertSame(0, DB::table('loan_instalments')->where('transaction_id', $paid[1]->id)->count());
        // The schedule does not repay what was borrowed, and the page says so.
        $this->assertFalse($this->figures($loan)['settles']);
        $this->page($this->alice, ['detail' => $loan->id])->assertSee('L\'échéancier ne solde pas le capital', false);
        $this->assertSame($register, $this->register());

        // One payment for one instalment: two payments near the same new instalment — the first keeps it, the other is detached.
        $other = $this->loan(null, ['name' => 'Autre prêt']);
        $other->repayEarly(CarbonImmutable::parse('2026-02-12'), 100000, 0);
        $other->match($this->instalment($other, 1), $paid[1]);
        $other->match($this->instalment($other, 2), $this->line($this->courant, '2026-02-12', -100000, 'VIR REMBOURSEMENT ANTICIPE EXEMPLE'));
        $kept = $other->replaceSchedule([
            ['due_on' => '2026-02-10', 'principal' => 500000, 'interest' => 0, 'insurance' => 0, 'fees' => 0, 'balance' => 500000],
            ['due_on' => '2026-03-10', 'principal' => 500000, 'interest' => 0, 'insurance' => 0, 'fees' => 0, 'balance' => 0],
        ]);
        // The instalment of the 5th of February is 5 days from the 10th: it takes it. The repayment of the 12th is 2 days
        // from it, but it is taken; the 10th of March is 26 days away: detached.
        $this->assertSame(['kept' => 1, 'detached' => [['number' => 2, 'due_on' => '2026-02-12']]], $kept);
        $this->assertSame([$paid[1]->id, null], [$this->instalment($other, 1)->transaction_id, $this->instalment($other, 2)->transaction_id]);
        $this->assertStringContainsString('échéancier importé : 2 échéance(s) ; 1 paiement(s) conservé(s), 1 détaché(s) — Alice Martin', implode(' | ', $this->history($other)));
    }
}
