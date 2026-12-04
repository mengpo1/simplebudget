<?php

namespace Tests\Feature\Exports;

use App\Enums\AssetType;
use App\Enums\CategoryKind;
use App\Enums\HealthPayer;
use App\Households\Sharing;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Loan;
use App\Models\Recurrence;
use App\Models\Reimbursement;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use Tests\Feature\Households\SplitCase;

/**
 * Nobody reads in a file what no page shows them (REQ-24, DF-016, INV-18): the private accounts of
 * somebody else — a member of the same household included —, the other line of a transfer, a health
 * refund, a loan, an asset, a history, the keys of another household; whatever identifier is sent,
 * whatever the role, and after a change of household.
 *
 * The household of HouseholdCase, read on 15 June 2026: Alice, Bob and Chloé share two joint
 * accounts; Carol and David are another household; Dana administers and belongs to none. Each
 * refusal is looked for in the raw text of every file the reader may ask for — names, labels,
 * identifiers and amounts —, and each of them is first found in a file of who may read it. Amounts
 * are looked for as a file writes them: ";-987,65;" in a CSV file, ":-98765," in a JSON one.
 */
class ExportPrivacyTest extends SplitCase
{
    use ReadsExports;

    private const NOBODY = '99999999-9999-4999-8999-999999999999';

    private User $david;

    /** @var array<string, Transaction> the lines of this test, by the name they have here */
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->david = User::factory()->inHousehold($this->durand)->create(['name' => 'David Durand', 'username' => 'david']);

        $this->lines['a1'] = $this->line($this->alice, $this->aliceCourant, '2026-01-10', -1111, 'Privé Alice');
        $this->lines['j1'] = $this->line($this->alice, $this->joint, '2026-01-12', -2222, 'Commun par Alice', $this->common('food.groceries'));
        $this->lines['j2'] = $this->line($this->bob, $this->joint, '2026-01-13', -3333, 'Commun par Bob');
        $this->lines['s1'] = $this->line($this->chloe, $this->jointSavings, '2026-01-14', 4444, 'Mise en commun');
        $this->lines['b1'] = $this->line($this->bob, $this->bobCourant, '2026-01-15', -98765, 'Secret courant Bob');
        $this->lines['b2'] = $this->line($this->bob, $this->bobLivret, '2026-01-16', 87654, 'Secret livret Bob');
        $this->lines['b3'] = $this->line($this->bob, $this->bobCourant, '2026-01-17', -76543, 'Secret retiré Bob');
        $this->lines['b3']->delete();
        $this->lines['c1'] = $this->line($this->carol, $this->durandJoint, '2026-01-18', -65432, 'Secret Durand');
    }

    /**
     * Every file a person may ask for, as the browser receives it.
     *
     * @return array<string, string>
     */
    private function files(User $reader): array
    {
        return [
            'register, CSV' => $this->csvFile($reader, ['tri' => 'date', 'sens' => 'asc']),
            'register, JSON' => $this->jsonFile($reader, ['tri' => 'date', 'sens' => 'asc']),
            'removed lines, CSV' => $this->csvFile($reader, ['type' => 'deleted']),
            'removed lines, JSON' => $this->jsonFile($reader, ['type' => 'deleted']),
            'everything' => $this->everything($reader),
        ];
    }

    /**
     * @param  list<string>  $secrets
     * @param  array<string, string>  $files
     */
    private function assertNowhere(array $secrets, array $files): void
    {
        foreach ($files as $name => $text) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $text, "The file « {$name} » says: {$secret}");
            }
        }
    }

    /**
     * Each of these texts is in one of these files at least: what is looked for elsewhere is what a file would say.
     *
     * @param  list<string>  $texts
     * @param  array<string, string>  $files
     */
    private function assertSaid(array $texts, array $files): void
    {
        $all = implode("\n", $files);
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $all, "No file of who may read it says: {$text}");
        }
    }

    /**
     * The names, in this test, of the lines whose identifiers are given — sorted.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function named(array $ids): array
    {
        $names = [];
        foreach ($this->lines as $name => $line) {
            $names[$line->id] = $name;
        }

        return $this->sorted(array_map(fn (string $id) => $names[$id] ?? 'a line of no name: '.$id, $ids));
    }

    /**
     * The records of a collection of the file of everything a person may read.
     *
     * @return list<array<string, mixed>>
     */
    private function collection(User $reader, string $key): array
    {
        return json_decode($this->everything($reader), true, flags: JSON_THROW_ON_ERROR)[$key];
    }

    /**
     * What Bob keeps on his private accounts, as a file would say it.
     *
     * @return list<string>
     */
    private function ofBob(): array
    {
        return [
            'Courant Bob', 'Livret Bob', $this->bobCourant->id, $this->bobLivret->id, '"opening_balance_cents":200000',
            'Secret courant Bob', 'Secret livret Bob', 'Secret retiré Bob', $this->lines['b1']->id, $this->lines['b2']->id, $this->lines['b3']->id,
            ';-987,65;', ':-98765,', ';876,54;', ':87654,', ';-765,43;', ':-76543,',
        ];
    }

    /**
     * The cross-check: for each person, the lines of each file are exactly those named by hand here.
     */
    public function test_each_person_reads_exactly_the_lines_of_the_accounts_they_see(): void
    {
        $expected = [
            [$this->alice, ['a1', 'j1', 'j2', 's1'], [], ['Compte commun', 'Courant Alice', 'Épargne commune']],
            [$this->bob, ['b1', 'b2', 'j1', 'j2', 's1'], ['b3'], ['Compte commun', 'Courant Bob', 'Livret Bob', 'Épargne commune']],
            [$this->chloe, ['j1', 'j2', 's1'], [], ['Compte commun', 'Épargne commune']],
            [$this->carol, ['c1'], [], ['Commun Durand']],
            [$this->david, ['c1'], [], ['Commun Durand']],
            [$this->admin, [], [], []],
        ];

        foreach ($expected as [$reader, $lines, $removed, $accounts]) {
            $files = $this->files($reader);

            $this->assertSame($lines, $this->named($this->csvIds($files['register, CSV'])), $reader->name);
            $this->assertSame($lines, $this->named($this->jsonIds($files['register, JSON'])), $reader->name);
            $this->assertSame($removed, $this->named($this->csvIds($files['removed lines, CSV'])), $reader->name);
            $this->assertSame($removed, $this->named($this->jsonIds($files['removed lines, JSON'])), $reader->name);
            // Everything: the lines of the register and the removed ones, and no other.
            $this->assertSame($this->sorted([...$lines, ...$removed]), $this->named($this->jsonIds($files['everything'])), $reader->name);
            $names = array_column(json_decode($files['everything'], true, flags: JSON_THROW_ON_ERROR)['accounts'], 'name');
            $this->assertSame($accounts, $this->sorted($names), $reader->name);
            // As many rows as lines: nothing counts a line the reader does not see.
            $this->assertSame(count($lines) + 1, substr_count($files['register, CSV'], "\r\n"), $reader->name);
        }
    }

    public function test_a_private_account_of_a_member_of_the_household_is_in_no_file_of_anybody_else(): void
    {
        $this->assertSaid($this->ofBob(), $this->files($this->bob));

        foreach ([$this->alice, $this->chloe, $this->carol, $this->david, $this->admin] as $reader) {
            $this->assertNowhere($this->ofBob(), $this->files($reader));
        }
        // And what Alice keeps private is in no file of Bob, who shares her household.
        $ofAlice = ['Courant Alice', $this->aliceCourant->id, 'Privé Alice', $this->lines['a1']->id, ';-11,11;', ':-1111,'];
        $this->assertSaid($ofAlice, $this->files($this->alice));
        $this->assertNowhere($ofAlice, $this->files($this->bob));
    }

    /**
     * An identifier sent by hand — of a line or an account of somebody else, of nothing, or no
     * identifier at all — names nothing: the answer is, byte for byte, the one given without it.
     */
    public function test_a_forged_identifier_changes_no_answer(): void
    {
        $mine = $this->lines['a1']->id;
        $others = [$this->lines['b1']->id, $this->lines['b3']->id, $this->lines['c1']->id, strtoupper($this->lines['b2']->id), self::NOBODY, 'texte quelconque', "' or 1=1 --", '*'];

        foreach (['csv', 'json'] as $format) {
            $ask = fn (array $input): string => (string) $this->ask($this->alice, $format, $input)->assertOk()->streamedContent();

            // Among ticked lines.
            $alone = $ask(['ids' => $mine]);
            $this->assertStringContainsString('Privé Alice', $alone);
            $this->assertSame($alone, $ask(['ids' => implode(',', [$mine, ...$others])]));
            $this->assertSame($alone, $ask(['ids' => implode(',', [...$others, $mine, ...$others])]));
            // Alone: the file of nothing, whatever was sent.
            $nothing = $ask(['ids' => self::NOBODY]);
            foreach ($others as $other) {
                $this->assertSame($nothing, $ask(['ids' => $other]), $other);
            }
            $this->assertSame($nothing, $ask(['ids' => implode(',', $others)]));
            $this->assertNowhere($this->ofBob(), [$format => $nothing]);

            // As the account of the filter: an account of somebody else is an account nobody has.
            $nowhere = $ask(['compte' => self::NOBODY]);
            $this->assertSame($nowhere, $ask(['compte' => $this->bobCourant->id]));
            $this->assertSame($nowhere, $ask(['compte' => $this->durandJoint->id]));
            $this->assertSame($nowhere, $ask(['compte' => $this->bobCourant->id.','.$this->bobLivret->id.','.$this->durandJoint->id]));
            $own = $ask(['compte' => $this->aliceCourant->id]);
            $this->assertStringContainsString('Privé Alice', $own);
            $this->assertSame($own, $ask(['compte' => $this->aliceCourant->id.','.$this->bobCourant->id]));
            $this->assertSame($own, $ask(['compte' => $this->bobLivret->id.','.$this->aliceCourant->id.','.self::NOBODY]));
            // As the category of the filter: a category of another household is a category nobody has.
            $this->assertSame($ask(['categorie' => self::NOBODY]), $ask(['categorie' => $this->common('food.groceries', $this->durand)->id]));
        }

        // A text or an amount of somebody else finds nothing: the file of no line.
        $header = $this->csvFile($this->alice, ['q' => 'aucune ligne ne dit cela']);
        $this->assertSame([], $this->csvIds($header));
        $this->assertSame($header, $this->csvFile($this->alice, ['q' => 'Secret courant Bob']));
        $this->assertSame($header, $this->csvFile($this->alice, ['libelle' => 'SECRET COURANT BOB']));
        $this->assertSame($header, $this->csvFile($this->alice, ['min' => '987,65', 'max' => '987,65']));
        // The file of everything reads nothing of what is sent with its form.
        $everything = $this->everything($this->alice);
        $forged = $this->actingAs($this->alice)->post(route('exports.data'), ['ids' => $this->lines['b1']->id, 'compte' => $this->bobCourant->id, 'user' => (string) $this->bob->id]);
        $this->assertSame($everything, $forged->assertOk()->streamedContent());
    }

    /**
     * A transfer between a joint account and a private account of Bob, each way. For Alice and
     * Chloé, who see one line of it, that line reads exactly as the line of a transfer whose other
     * line is unknown: funds entering or leaving, and nothing of a transfer, another line or another
     * account. For Bob, who declared it and sees both lines, it is internal.
     */
    public function test_the_line_of_a_transfer_says_nothing_of_a_line_the_reader_does_not_see(): void
    {
        $this->signIn($this->bob);
        $in = Transfer::between($this->bobCourant, $this->joint, 80000, $this->day('2026-02-01'), 'Apport au commun');
        $out = Transfer::between($this->joint, $this->bobLivret, 30000, $this->day('2026-02-02'), 'Reprise du commun');
        // The same two lines of the joint account, told to be transfers whose other line is nowhere.
        $this->lines['in alone'] = $this->line($this->bob, $this->joint, '2026-02-01', 80000, 'Apport au commun');
        $this->lines['out alone'] = $this->line($this->bob, $this->joint, '2026-02-02', -30000, 'Reprise du commun');
        $inAlone = Transfer::ofSingleLeg($this->lines['in alone'], true);
        $outAlone = Transfer::ofSingleLeg($this->lines['out alone'], true);
        foreach ([['in', $in], ['out', $out]] as [$name, $transfer]) {
            foreach ($transfer->transactions()->get() as $leg) {
                $this->lines[$name.($leg->account_id === $this->joint->id ? ' joint' : ' private')] = $leg;
            }
        }
        $hidden = [
            $this->lines['in private']->id, $this->lines['out private']->id, $in->id, $out->id, $inAlone->id, $outAlone->id,
            'Courant Bob', 'Livret Bob', $this->bobCourant->id, $this->bobLivret->id, ';-800,00;', ':-80000,', ';300,00;', ':30000,', 'internal_transfer', 'Virement interne',
        ];
        $told = fn (string $nature, int $cents, string $on, string $label): array => [
            'booked_on' => $on, 'future_dated' => false, 'account' => ['id' => $this->joint->id, 'name' => 'Compte commun'], 'label' => $label, 'original_label' => $label,
            'amount_cents' => $cents, 'currency' => 'EUR', 'category' => null, 'nature' => $nature, 'fixed_charge' => false, 'exceptional' => false, 'deleted' => false,
        ];
        $history = fn (int $cents, string $on, string $label): array => [[
            'at' => '2026-06-15T10:00:00Z', 'action' => 'created', 'by' => 'Bob Martin', 'booked_on' => $on, 'account' => ['id' => $this->joint->id, 'name' => 'Compte commun'],
            'label' => $label, 'amount_cents' => $cents, 'category' => null, 'category_source' => null, 'fixed_charge' => null, 'exceptional' => false,
        ]];

        foreach ([$this->alice, $this->chloe] as $reader) {
            $files = $this->files($reader);
            $this->assertNowhere($hidden, $files);

            // In the register: each line as the line whose other line is unknown, apart from its identifier.
            $register = collect(json_decode($files['register, JSON'], true, flags: JSON_THROW_ON_ERROR)['transactions'])->keyBy('id');
            $everything = collect(json_decode($files['everything'], true, flags: JSON_THROW_ON_ERROR)['transactions'])->keyBy('id');
            foreach ([['in', 'funds_in', 80000, '2026-02-01', 'Apport au commun'], ['out', 'funds_out', -30000, '2026-02-02', 'Reprise du commun']] as [$name, $nature, $cents, $on, $label]) {
                $seen = $this->lines[$name.' joint']->id;
                $alone = $this->lines[$name.' alone']->id;
                $this->assertSame(['id' => $seen] + $told($nature, $cents, $on, $label), $register[$seen]);
                $this->assertSame(['id' => $alone] + $told($nature, $cents, $on, $label), $register[$alone]);
                $rest = ['history' => $history($cents, $on, $label), 'health' => null, 'splits' => []];
                $this->assertSame(['id' => $seen] + $told($nature, $cents, $on, $label) + $rest, $everything[$seen]);
                $this->assertSame(['id' => $alone] + $told($nature, $cents, $on, $label) + $rest, $everything[$alone]);
            }
            // The same in the CSV file: two rows that differ by their identifier alone.
            $rows = [];
            foreach (explode("\r\n", $files['register, CSV']) as $row) {
                $rows[substr($row, 0, 36)] = substr($row, 36);
            }
            $this->assertSame(';2026-02-01;"Compte commun";"Apport au commun";"Apport au commun";800,00;EUR;;;"Entrée de fonds";non;non;non;non', $rows[$this->lines['in joint']->id]);
            $this->assertSame($rows[$this->lines['in joint']->id], $rows[$this->lines['in alone']->id]);
            $this->assertSame(';2026-02-02;"Compte commun";"Reprise du commun";"Reprise du commun";-300,00;EUR;;;"Sortie de fonds";non;non;non;non', $rows[$this->lines['out joint']->id]);
            $this->assertSame($rows[$this->lines['out joint']->id], $rows[$this->lines['out alone']->id]);
            // A transfer is told to who declared it, and to nobody else.
            $this->assertSame([], $this->collection($reader, 'transfers'));
            // The filters count these lines as the register does: funds crossing what the reader sees.
            $this->assertSame(['in alone', 'in joint'], $this->named($this->csvIds($this->csvFile($reader, ['type' => 'funds_in']))));
            $this->assertSame(['out alone', 'out joint'], $this->named($this->jsonIds($this->jsonFile($reader, ['type' => 'funds_out']))));
        }

        // Bob declared them and sees every line: internal where both lines are his to see, funds where one is nowhere.
        $bob = collect(json_decode($this->jsonFile($this->bob), true, flags: JSON_THROW_ON_ERROR)['transactions'])->pluck('nature', 'id')->all();
        $natures = [];
        foreach (['in joint', 'in private', 'out joint', 'out private', 'in alone', 'out alone'] as $name) {
            $natures[$name] = $bob[$this->lines[$name]->id];
        }
        $this->assertSame([
            'in joint' => 'internal_transfer', 'in private' => 'internal_transfer', 'out joint' => 'internal_transfer', 'out private' => 'internal_transfer',
            'in alone' => 'funds_in', 'out alone' => 'funds_out',
        ], $natures);
        $transfers = collect($this->collection($this->bob, 'transfers'))->keyBy('id')->map(fn (array $transfer) => [$transfer['confirmed'], $transfer['removed'], $this->named($transfer['transaction_ids'])])->all();
        $this->assertSame([
            $in->id => [true, false, ['in joint', 'in private']], $out->id => [true, false, ['out joint', 'out private']],
            $inAlone->id => [true, false, ['in alone']], $outAlone->id => [true, false, ['out alone']],
        ], array_replace([$in->id => null, $out->id => null, $inAlone->id => null, $outAlone->id => null], $transfers));
    }

    /**
     * What a person writes on accounts of their own — a refund set against an expense of the joint
     * account, a transfer, a loan, an asset, a recurring expense and its alert —, and what another
     * household decides for itself, changes no file of anybody else: not by one byte.
     */
    public function test_what_somebody_else_keeps_private_changes_no_file_by_a_byte(): void
    {
        // A medical expense of the joint account: seen by Alice, Bob and Chloé.
        $this->lines['care'] = $this->line($this->bob, $this->joint, '2026-03-01', -5000, 'Consultation généraliste', $this->common('health.care'));
        $readers = ['Alice' => $this->alice, 'Chloé' => $this->chloe, 'Carol' => $this->carol, 'Dana' => $this->admin];
        $before = array_map($this->files(...), $readers);

        // Bob receives the refund on his private account and sets it against the expense: seen by him alone (AD-022).
        $this->lines['refund'] = $this->line($this->bob, $this->bobCourant, '2026-03-10', 3500, 'Retour de soins');
        $relation = Reimbursement::attach($this->lines['care'], $this->lines['refund'], 3500, HealthPayer::Mutual);
        $transfer = Transfer::between($this->bobCourant, $this->bobLivret, 12300, $this->day('2026-03-11'), 'Entre mes comptes');
        $loan = Loan::open($this->bobCourant, [
            'name' => 'Prêt caché de Bob', 'lender' => 'Prêteur Discret', 'principal_cents' => 7654300, 'started_on' => '2026-01-05', 'rate_milli_percent' => 3210,
            'instalments' => 24, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0, 'first_due_on' => '2026-02-05', 'followed_from' => null,
        ]);
        $observation = $loan->addObservation($this->day('2026-05-31'), 7000100);
        $asset = Asset::open('Bien caché de Bob', AssetType::RealEstate, $this->day('2026-01-01'), false);
        $valuation = $asset->addValuation($this->day('2026-02-01'), 54321000);
        foreach (['2026-03-05', '2026-04-06', '2026-05-05', '2026-06-05'] as $day) {
            $this->line($this->bob, $this->bobCourant, $day, -1349, 'PRLV SEPA STREAMFLIX');
        }
        Detector::refresh($this->bobCourant, $this->day('2026-06-15'));
        $recurrence = Recurrence::query()->sole();
        $alert = Alert::query()->sole();

        $ofBob = [
            ...$this->ofBob(),
            'Retour de soins', $this->lines['refund']->id, $relation->id, ':3500,', 'mutual',
            'Entre mes comptes', $transfer->id, ':-12300,', ':12300,',
            'Prêt caché de Bob', 'Prêteur Discret', $loan->id, $observation->id, ':7654300,', ':7000100,', '"rate_milli_percent":3210',
            'Bien caché de Bob', $asset->id, $valuation->id, ':54321000}',
            'STREAMFLIX', 'Streamflix', $recurrence->id, $alert->id, ':-1349,',
        ];
        // All of it is in the file of Bob…
        $this->assertSaid([...$ofBob, ';35,00;', ';-13,49;', ';-123,00;', ';123,00;'], $this->files($this->bob));
        $this->assertSame([[$this->lines['care']->id, $this->lines['refund']->id, 3500]], array_map(
            fn (array $told) => [$told['expense_id'], $told['refund_id'], $told['amount_cents']],
            $this->collection($this->bob, 'reimbursements'),
        ));
        // … and no file of anybody else changed, nor says any of it.
        foreach ($readers as $name => $reader) {
            $files = $this->files($reader);
            $this->assertSame($before[$name], $files, $name);
            $this->assertNowhere([...$ofBob, ';35,00;', ';-13,49;', ';-123,00;', ';123,00;'], $files);
        }
        // The expense of the joint account reads for Alice as it always did: an expense, of which nothing is refunded.
        $this->assertSame([], $this->collection($this->alice, 'reimbursements'));
        $this->assertStringContainsString($this->lines['care']->id.';2026-03-01;"Compte commun";"Consultation généraliste";"Consultation généraliste";-50,00;EUR;Santé;', $before['Alice']['register, CSV']);

        // The other household decides its key, splits a line by hand and values a house: its own business.
        $readers = ['Alice' => $this->alice, 'Bob' => $this->bob, 'Chloé' => $this->chloe, 'Dana' => $this->admin];
        $before = array_map($this->files(...), $readers);
        $this->signIn($this->carol);
        $shares = [$this->carol->id => 6000, $this->david->id => 4000];
        $key = SplitKey::define($this->day('2026-01-01'), $shares, Sharing::consequences($this->day('2026-01-01'), $shares)['token']);
        $split = TransactionSplit::correct($this->lines['c1'], [$this->carol->id => 2500, $this->david->id => 7500]);
        $house = Asset::open('Maison Durand', AssetType::RealEstate, $this->day('2026-01-01'), true);
        $house->addValuation($this->day('2026-02-01'), 33300000);

        $ofDurand = ['Commun Durand', $this->durandJoint->id, 'Secret Durand', $this->lines['c1']->id, ':-65432,', $key->id, $split->id, '"share":7500', 'Maison Durand', $house->id, ':33300000}', 'Carol Durand', 'David Durand'];
        $this->assertSaid([...$ofDurand, ';-654,32;'], $this->files($this->carol));
        // David reads what Carol reads of their household: the same file of everything.
        $this->assertSame($this->everything($this->carol), $this->everything($this->david));
        foreach ($readers as $name => $reader) {
            $files = $this->files($reader);
            $this->assertSame($before[$name], $files, $name);
            $this->assertNowhere([...$ofDurand, ';-654,32;'], $files);
        }
    }

    /**
     * An administrator reads what they see as a user, and no more: nothing when they have no
     * account — and becoming one adds nothing to any file.
     */
    public function test_an_administrator_reads_no_more_than_anybody(): void
    {
        $everybody = [
            'Compte commun', 'Épargne commune', 'Courant Alice', 'Commun Durand', 'Privé Alice', 'Commun par Alice', 'Commun par Bob', 'Mise en commun', 'Secret Durand',
            'Alice Martin', 'Bob Martin', 'Chloé Martin', 'Carol Durand', 'David Durand', 'Foyer Martin', 'Foyer Durand',
            ...$this->ofBob(), ...array_map(fn (Transaction $line) => $line->id, array_values($this->lines)),
            $this->joint->id, $this->jointSavings->id, $this->aliceCourant->id, $this->durandJoint->id,
        ];
        $files = $this->files($this->admin);

        $this->assertNowhere($everybody, $files);
        $this->assertSame("\u{FEFF}identifiant;date;compte;libelle;libelle_original;montant;devise;categorie;sous_categorie;nature;charge_fixe;exceptionnelle;supprimee;datee_dans_le_futur\r\n", $files['register, CSV']);
        $this->assertSame(
            '{"format":"simplebudget-export","version":1,"scope":"transactions","exported_at":"2026-06-15T10:00:00Z",'."\n".'"filters":{"sort":"date","direction":"asc"},'."\n".'"transactions":['."\n".']'."\n".'}'."\n",
            $files['register, JSON'],
        );
        // Of everything: the categories that are their own, like anybody without household, and nothing else.
        $all = json_decode($files['everything'], true, flags: JSON_THROW_ON_ERROR);
        foreach (['accounts', 'transactions', 'transfers', 'reimbursements', 'recurrences', 'alerts', 'loans', 'assets', 'split_keys'] as $key) {
            $this->assertSame([], $all[$key], $key);
        }
        $this->assertNotSame([], $all['categories']);
        $this->assertSame([false], array_values(array_unique(array_column($all['categories'], 'common'))));

        // Chloé becomes an administrator: her files are, byte for byte, what they were.
        $before = $this->files($this->chloe);
        $this->chloe->forceFill(['is_admin' => true])->save();
        $this->assertSame($before, $this->files($this->chloe));
        $this->assertNowhere([...$this->ofBob(), 'Courant Alice', 'Privé Alice', 'Commun Durand', 'Secret Durand'], $this->files($this->chloe));
    }

    /**
     * After a change of household, a file holds what the pages now show, and nothing of the
     * household left: neither its joint accounts, nor the line of a transfer that stayed there, nor
     * its keys, nor a category of it in the history of a line that went along.
     */
    public function test_a_change_of_household_changes_what_a_file_holds(): void
    {
        $key = $this->key($this->alice, '2026-01-01', $this->shares(5000, 3000, 2000));
        $durandShares = [$this->carol->id => 6000, $this->david->id => 4000];
        $this->signIn($this->carol);
        $durandKey = SplitKey::define($this->day('2026-01-01'), $durandShares, Sharing::consequences($this->day('2026-01-01'), $durandShares)['token']);
        // A private line of Bob, in a common category of his household and then in one it made for itself.
        $sport = $this->common('leisure.sport');
        $custom = $this->custom($this->martin, 'Sur mesure Martin');
        $this->signIn($this->bob);
        $this->lines['b1']->categorise($sport);
        $this->lines['b2']->categorise($custom);
        $transfer = Transfer::between($this->bobCourant, $this->joint, 80000, $this->day('2026-02-01'), 'Apport au commun');
        foreach ($transfer->transactions()->get() as $leg) {
            $this->lines[$leg->account_id === $this->joint->id ? 't joint' : 't private'] = $leg;
        }
        $ofMartin = [
            'Compte commun', 'Épargne commune', $this->joint->id, $this->jointSavings->id, 'Commun par Alice', 'Commun par Bob', 'Mise en commun',
            $this->lines['j1']->id, $this->lines['j2']->id, $this->lines['s1']->id, $this->lines['t joint']->id, ';-22,22;', ':-2222,', ';-33,33;', ':-3333,', ';44,44;', ':4444,', ';800,00;', ':80000,',
            $key->id, 'Alice Martin', 'Chloé Martin', $sport->id, $custom->id, $this->common('food.groceries')->id, 'internal_transfer', 'Virement interne',
        ];
        $ofDurand = ['Commun Durand', $this->durandJoint->id, 'Secret Durand', $this->lines['c1']->id, ';-654,32;', ':-65432,', $durandKey->id, 'Carol Durand', 'David Durand'];

        // While Bob is a member: all of it is his to read, and nothing of the other household.
        $files = $this->files($this->bob);
        $this->assertSaid($ofMartin, $files);
        $this->assertNowhere($ofDurand, $files);
        $this->assertSame(['b1', 'b2', 'b3', 'j1', 'j2', 's1', 't joint', 't private'], $this->named($this->jsonIds($files['everything'])));

        // Bob leaves his household, as the administration page does it.
        $this->move($this->bob, null);

        $files = $this->files($this->bob);
        $this->assertNowhere([...$ofMartin, ...$ofDurand], $files);
        $this->assertSame(['b1', 'b2', 't private'], $this->named($this->csvIds($files['register, CSV'])));
        $this->assertSame(['b1', 'b2', 'b3', 't private'], $this->named($this->jsonIds($files['everything'])));
        $all = json_decode($files['everything'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Courant Bob', 'Livret Bob'], $this->sorted(array_column($all['accounts'], 'name')));
        $this->assertSame([], $all['split_keys']);
        // His line of the transfer is now funds leaving what he sees. The change of household split the transfer in two
        // (AD-024, A1): he reads one that names his line alone, the holder of the joint account one that names the other.
        $told = collect($all['transactions'])->keyBy('id');
        $this->assertSame('funds_out', $told[$this->lines['t private']->id]['nature']);
        $this->assertSame([[$this->lines['t private']->id]], array_column($all['transfers'], 'transaction_ids'));
        $ofAlice = $this->collection($this->alice, 'transfers');
        $this->assertSame([[$this->lines['t joint']->id]], array_column($ofAlice, 'transaction_ids'));
        $this->assertNotSame($all['transfers'][0]['id'], $ofAlice[0]['id']);
        $this->assertNowhere([$ofAlice[0]['id']], $files);
        $this->assertNowhere([$all['transfers'][0]['id'], $this->lines['t private']->id], $this->files($this->alice));
        // The category his line had in the household is nowhere, its history included: he no longer sees it. The change
        // of household gave the line, and its history, his own copy of the same entry (AD-024, A4).
        $sportOfBob = ['id' => $this->own($this->bob, 'leisure.sport')->id, 'name' => 'Sport', 'parent' => ['id' => $this->own($this->bob, 'leisure')->id, 'name' => 'Loisirs et vacances']];
        $this->assertSame($sportOfBob, $told[$this->lines['b1']->id]['category']);
        $this->assertSame([[null, null], [$sportOfBob, 'manual']], array_map(fn (array $version) => [$version['category'], $version['category_source']], $told[$this->lines['b1']->id]['history']));
        // What the household made for itself was copied for him alone: the same name, an identifier of his own.
        $copy = $told[$this->lines['b2']->id]['category'];
        $this->assertSame(['Sur mesure Martin', null], [$copy['name'], $copy['parent']]);
        $this->assertNotSame($custom->id, $copy['id']);
        $this->assertSame([[null, null], [$copy, 'manual']], array_map(fn (array $version) => [$version['category'], $version['category_source']], $told[$this->lines['b2']->id]['history']));
        // Those who stay read what they read, and still nothing of his.
        foreach ([$this->alice, $this->chloe] as $reader) {
            $staying = $this->files($reader);
            $this->assertNowhere($this->ofBob(), $staying);
            $this->assertSaid(['Commun par Bob', $this->lines['j2']->id, $this->lines['t joint']->id, 'Bob Martin'], $staying);
        }
        $this->assertSame(['a1', 'j1', 'j2', 's1', 't joint'], $this->named($this->csvIds($this->csvFile($this->alice))));

        // Bob joins the other household: its joint account and its keys are his to read from that day; nothing of the first.
        $this->move($this->bob, $this->durand);

        $files = $this->files($this->bob);
        $this->assertNowhere($ofMartin, $files);
        $this->assertSaid($ofDurand, $files);
        $this->assertSame(['b1', 'b2', 'c1', 't private'], $this->named($this->csvIds($files['register, CSV'])));
        $this->assertSame(['Commun Durand', 'Courant Bob', 'Livret Bob'], $this->sorted(array_column(json_decode($files['everything'], true, flags: JSON_THROW_ON_ERROR)['accounts'], 'name')));
        // And those of that household read nothing of what he keeps private.
        foreach ([$this->carol, $this->david] as $reader) {
            $this->assertNowhere($this->ofBob(), $this->files($reader));
            $this->assertSame(['c1'], $this->named($this->csvIds($this->csvFile($reader))));
        }
    }

    /**
     * A member of a household may keep a category for themselves. It only goes on lines that nobody
     * else sees — a line takes a category that everybody who sees its account sees (R-17) —, and
     * nothing of it is in a file of anybody else, whatever identifier they send.
     */
    public function test_a_category_somebody_keeps_private_is_in_no_file_of_anybody_else(): void
    {
        $leisure = $this->common('leisure');
        $private = new Category(['name' => 'Jardin secret de Bob']);
        $private->forceFill(['user_id' => $this->bob->id, 'parent_id' => $leisure->id, 'kind' => CategoryKind::Expense])->save();
        $this->signIn($this->bob);
        $this->lines['b1']->categorise($private);
        $this->assertStringContainsString('que voient tous ceux qui voient son compte', $this->refusal(fn () => $this->lines['j2']->categorise($private)));
        $secrets = ['Jardin secret de Bob', $private->id];

        // Bob reads his category, under the common one: on his line, in its history, among his categories, and as a filter.
        $named = ['id' => $private->id, 'name' => 'Jardin secret de Bob', 'parent' => ['id' => $leisure->id, 'name' => 'Loisirs et vacances']];
        $ofBob = collect($this->collection($this->bob, 'transactions'))->keyBy('id')[$this->lines['b1']->id];
        $this->assertSame($named, $ofBob['category']);
        $this->assertSame([[null, null], [$named, 'manual']], array_map(fn (array $version) => [$version['category'], $version['category_source']], $ofBob['history']));
        $this->assertStringContainsString(';"Secret courant Bob";"Secret courant Bob";-987,65;EUR;"Loisirs et vacances";"Jardin secret de Bob";Dépense;non;non;non', $this->csvFile($this->bob));
        $this->assertContains($private->id, array_column($this->collection($this->bob, 'categories'), 'id'));
        $this->assertSame(['b1'], $this->named($this->csvIds($this->csvFile($this->bob, ['categorie' => $private->id]))));
        $this->assertStringContainsString('"filters":{"category":"'.$private->id.'",', $this->jsonFile($this->bob, ['categorie' => $private->id]));

        foreach ([$this->alice, $this->chloe, $this->carol, $this->admin] as $reader) {
            $this->assertNowhere($secrets, $this->files($reader));
            $this->assertNotContains('Jardin secret de Bob', array_column($this->collection($reader, 'categories'), 'name'));
            // Sent as a filter, it is a category nobody has: the same answer, byte for byte.
            $this->assertSame($this->csvFile($reader, ['categorie' => self::NOBODY]), $this->csvFile($reader, ['categorie' => $private->id]));
            $this->assertSame($this->jsonFile($reader, ['categorie' => self::NOBODY]), $this->jsonFile($reader, ['categorie' => $private->id]));
        }
    }

    /**
     * No file says what a person signs in with, nor anything of the kind: a person is named by the
     * name the pages show, and by nothing else.
     */
    public function test_no_file_says_how_anybody_signs_in(): void
    {
        $this->key($this->alice, '2026-01-01', $this->shares(5000, 3000, 2000));
        $secrets = ['password', 'remember_token', 'auth_generation', 'two_factor', 'username', 'session', '"email"', '"user_id"', '"owner_id"', '"household_id"', '"created_by"'];
        foreach (User::withoutGlobalScope(VisibleToCurrentUser::class)->get() as $user) {
            // What each person signs in with, and what the database keeps of their password.
            array_push($secrets, '"'.$user->username.'"', (string) $user->password, (string) $user->remember_token);
        }

        foreach ([$this->alice, $this->bob, $this->chloe, $this->carol, $this->admin] as $reader) {
            $this->assertNowhere($secrets, $this->files($reader));
        }
        // People are named: who holds a joint account, who wrote a line, who has a part in a key.
        $this->assertSaid(['"holder":"Chloé Martin"', '"by":"Bob Martin"', '"member":"Alice Martin"'], $this->files($this->alice));
    }
}
