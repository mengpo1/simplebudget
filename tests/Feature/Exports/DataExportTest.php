<?php

namespace Tests\Feature\Exports;

use App\Enums\AssetType;
use App\Enums\HealthPayer;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\HealthFollowup;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Recurrence;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\Transfer;
use App\Recurring\Detector;
use Tests\Feature\Households\SplitCase;

/**
 * The file of everything a person may read (REQ-24, DF-033, docs/EXPORTS.md): one JSON document,
 * versioned, with each kind of record in a collection of its own — accounts, categories, lines with
 * their history, transfers, health refunds, recurring expenses, alerts, loans, assets and keys.
 *
 * The household of HouseholdCase, read by Alice on 15 June 2026 at noon in Paris (10:00 in UTC).
 * What is expected of each record is written by hand from what the test wrote; the schedule of the
 * loan is the one LoanCase worked out apart from the code: 10 000,00 at 5 % over 12 months.
 */
class DataExportTest extends SplitCase
{
    use ReadsExports;

    private const NOW = '2026-06-15T10:00:00Z';

    /** Each instalment of the loan: day, principal, interest, what is left after it — worked out by hand (LoanCase). */
    private const SCHEDULE = [
        1 => ['2026-02-05', 81440, 4167, 918560], 2 => ['2026-03-05', 81780, 3827, 836780], 3 => ['2026-04-05', 82120, 3487, 754660],
        4 => ['2026-05-05', 82463, 3144, 672197], 5 => ['2026-06-05', 82806, 2801, 589391], 6 => ['2026-07-05', 83151, 2456, 506240],
        7 => ['2026-08-05', 83498, 2109, 422742], 8 => ['2026-09-05', 83846, 1761, 338896], 9 => ['2026-10-05', 84195, 1412, 254701],
        10 => ['2026-11-05', 84546, 1061, 170155], 11 => ['2026-12-05', 84898, 709, 85257], 12 => ['2027-01-05', 85257, 355, 0],
    ];

    /**
     * @return array<string, mixed> the file of everything Alice may read, decoded
     */
    private function read(): array
    {
        return json_decode($this->everything($this->alice), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{id: string, name: string}
     */
    private function jointAccount(): array
    {
        return ['id' => $this->joint->id, 'name' => 'Compte commun'];
    }

    public function test_the_file_is_a_versioned_document_with_one_collection_for_each_kind_of_record(): void
    {
        $this->line($this->alice, $this->joint, '2026-02-03', -12000, 'Courses « du mois » a/b');

        $raw = $this->everything($this->alice);

        $this->assertStringStartsWith('{"format":"simplebudget-export","version":1,"scope":"data","exported_at":"2026-06-15T10:00:00Z",'."\n".'"accounts":['."\n".'{"id":"', $raw);
        $this->assertStringEndsWith("\n]\n}\n", $raw);
        // The collections, in the order of the documentation, each opened on a line of its own.
        preg_match_all('/^"([a-z_]+)":\[$/m', $raw, $collections);
        $this->assertSame(['accounts', 'categories', 'transactions', 'transfers', 'reimbursements', 'recurrences', 'alerts', 'loans', 'assets', 'split_keys'], $collections[1]);
        $this->assertSame(['format', 'version', 'scope', 'exported_at', 'accounts', 'categories', 'transactions', 'transfers', 'reimbursements', 'recurrences', 'alerts', 'loans', 'assets', 'split_keys'], array_keys(json_decode($raw, true, flags: JSON_THROW_ON_ERROR)));
        // Text as it is: accents and slashes are not escaped; a quote is, as JSON wants it.
        $this->assertStringContainsString('"label":"Courses « du mois » a/b"', $raw);
        $this->assertStringNotContainsString('\u00', $raw);
        $this->assertStringNotContainsString('\/', $raw);
        // No amount is anything but a whole number of cents.
        $this->assertSame(0, preg_match('/_cents":(?!-?\d+[,}]|null[,}])/', $raw));
    }

    public function test_accounts_and_categories(): void
    {
        $file = $this->read();

        $accounts = collect($file['accounts'])->keyBy('name')->map(fn (array $account) => array_diff_key($account, ['name' => true]))->all();
        ksort($accounts);
        $this->assertSame([
            'Compte commun' => ['id' => $this->joint->id, 'type' => 'checking', 'joint' => true, 'holder' => 'Alice Martin', 'available' => true, 'opening_balance_cents' => 100000, 'opening_balance_on' => '2025-12-31', 'archived' => false],
            'Courant Alice' => ['id' => $this->aliceCourant->id, 'type' => 'checking', 'joint' => false, 'holder' => 'Alice Martin', 'available' => true, 'opening_balance_cents' => 0, 'opening_balance_on' => '2025-12-31', 'archived' => false],
            'Épargne commune' => ['id' => $this->jointSavings->id, 'type' => 'checking', 'joint' => true, 'holder' => 'Chloé Martin', 'available' => true, 'opening_balance_cents' => 0, 'opening_balance_on' => '2025-12-31', 'archived' => false],
        ], $accounts);

        $categories = collect($file['categories'])->keyBy('id');
        $food = $this->common('food');
        $groceries = $this->common('food.groceries');
        $this->assertSame(['id' => $food->id, 'name' => 'Alimentation', 'kind' => 'expense', 'common' => true, 'archived' => false, 'parent' => null], $categories[$food->id]);
        $this->assertSame(['id' => $groceries->id, 'name' => 'Courses', 'kind' => 'expense', 'common' => true, 'archived' => false, 'parent' => ['id' => $food->id, 'name' => 'Alimentation']], $categories[$groceries->id]);
        $this->assertContains('income', array_column($file['categories'], 'kind'));
        // Those of the household of Alice, each once; none of the other household.
        $this->assertCount(count($file['categories']), $categories);
        $this->assertArrayNotHasKey($this->common('food', $this->durand)->id, $categories->all());
    }

    public function test_lines_with_their_history_their_health_follow_up_and_their_splits(): void
    {
        $this->key($this->alice, '2026-01-01', $this->shares(5000, 3000, 2000));
        $groceries = $this->common('food.groceries');
        $care = $this->common('health.care');
        $category = fn ($sub, string $name, string $code, string $above): array => ['id' => $sub->id, 'name' => $name, 'parent' => ['id' => $this->common($code)->id, 'name' => $above]];

        // A line of the joint account: written, classified, its label corrected, then split by hand.
        $shopping = $this->line($this->alice, $this->joint, '2026-02-03', -12000, 'Courses du mois', $groceries);
        $shopping->update(['label' => 'Courses de février']);
        $split = TransactionSplit::correct($shopping, $this->shares(2500, 2500, 5000));
        // A medical expense of which 15,00 is still expected, and the refund set against it.
        $expense = $this->line($this->alice, $this->joint, '2026-03-01', -5000, 'Consultation généraliste', $care);
        HealthFollowup::expect($expense, 1500);
        $refund = $this->line($this->alice, $this->joint, '2026-03-10', 3500, 'Retour de soins');
        $relation = Reimbursement::attach($expense, $refund, 3500, HealthPayer::HealthInsurance);
        // A line written by mistake, removed.
        $mistake = $this->line($this->alice, $this->aliceCourant, '2026-04-05', -700, 'Saisie par erreur');
        $mistake->delete();
        // 200,00 from the private account of Alice to the joint account.
        $transfer = Transfer::between($this->aliceCourant, $this->joint, 20000, $this->day('2026-04-01'), 'Apport de la quinzaine');
        $legs = $transfer->transactions()->get();
        $from = $legs->firstWhere('amount_cents', -20000);
        $to = $legs->firstWhere('amount_cents', 20000);

        $file = $this->read();
        $lines = collect($file['transactions'])->keyBy('id');

        $this->assertCount(6, $file['transactions']);
        $version = fn (string $action, string $label, ?array $category, ?string $source, int $cents = -12000): array => [
            'at' => self::NOW, 'action' => $action, 'by' => 'Alice Martin', 'booked_on' => '2026-02-03', 'account' => $this->jointAccount(), 'label' => $label,
            'amount_cents' => $cents, 'category' => $category, 'category_source' => $source, 'fixed_charge' => null, 'exceptional' => false,
        ];
        $this->assertSame([
            'id' => $shopping->id, 'booked_on' => '2026-02-03', 'future_dated' => false, 'account' => $this->jointAccount(), 'label' => 'Courses de février', 'original_label' => 'Courses du mois',
            'amount_cents' => -12000, 'currency' => 'EUR', 'category' => $category($groceries, 'Courses', 'food', 'Alimentation'),
            'nature' => 'expense', 'fixed_charge' => false, 'exceptional' => false, 'deleted' => false,
            'history' => [
                $version('created', 'Courses du mois', null, null),
                $version('updated', 'Courses du mois', $category($groceries, 'Courses', 'food', 'Alimentation'), 'manual'),
                $version('updated', 'Courses de février', $category($groceries, 'Courses', 'food', 'Alimentation'), 'manual'),
            ],
            'health' => null,
            'splits' => [[
                'id' => $split->id,
                'shares' => [['member' => 'Alice Martin', 'share' => 2500], ['member' => 'Bob Martin', 'share' => 2500], ['member' => 'Chloé Martin', 'share' => 5000]],
                'created_at' => self::NOW, 'created_by' => 'Alice Martin', 'removed_at' => null, 'removed_by' => null,
            ]],
        ], $lines[$shopping->id]);

        // The expense: what is still expected of it. The refund: who paid it back; it lowers the health expenses, in the category of the expense.
        $this->assertSame(['payer' => null, 'expected_cents' => 1500, 'closed' => false], $lines[$expense->id]['health']);
        $this->assertSame(['payer' => 'health_insurance', 'expected_cents' => null, 'closed' => false], $lines[$refund->id]['health']);
        $this->assertSame([3500, 'expense', $category($care, 'Médecins et soins', 'health', 'Santé')], [$lines[$refund->id]['amount_cents'], $lines[$refund->id]['nature'], $lines[$refund->id]['category']]);
        $this->assertSame([[
            'id' => $relation->id, 'expense_id' => $expense->id, 'refund_id' => $refund->id, 'amount_cents' => 3500,
            'created_at' => self::NOW, 'created_by' => 'Alice Martin', 'undone_at' => null, 'undone_by' => null,
        ]], $file['reimbursements']);

        // The removed line is there, said to be removed, with the whole of its history.
        $this->assertSame([true, 'Saisie par erreur', -700, ['created', 'deleted']], [
            $lines[$mistake->id]['deleted'], $lines[$mistake->id]['label'], $lines[$mistake->id]['amount_cents'], array_column($lines[$mistake->id]['history'], 'action'),
        ]);

        // The transfer Alice declared, with its two lines: internal to what she sees, and no category that counts.
        $this->assertSame([['id' => $transfer->id, 'confirmed' => true, 'removed' => false, 'transaction_ids' => $this->sorted([$from->id, $to->id])]], $file['transfers']);
        $this->assertSame([-20000, 'internal_transfer', null, 'Courant Alice'], [$lines[$from->id]['amount_cents'], $lines[$from->id]['nature'], $lines[$from->id]['category'], $lines[$from->id]['account']['name']]);
        $this->assertSame([20000, 'internal_transfer', null, 'Compte commun'], [$lines[$to->id]['amount_cents'], $lines[$to->id]['nature'], $lines[$to->id]['category'], $lines[$to->id]['account']['name']]);

        // The key of the household: 50 %, 30 % and 20 %, decided by Alice from 1 January on.
        $this->assertCount(1, $file['split_keys']);
        $this->assertSame(
            ['starts_on' => '2026-01-01', 'reason' => 'defined', 'shares' => [['member' => 'Alice Martin', 'share' => 5000], ['member' => 'Bob Martin', 'share' => 3000], ['member' => 'Chloé Martin', 'share' => 2000]],
                'decided_at' => self::NOW, 'decided_by' => 'Alice Martin', 'replaced_at' => null, 'replaced_by' => null],
            array_diff_key($file['split_keys'][0], ['id' => true]),
        );
    }

    public function test_a_loan_with_its_schedule_what_pays_it_and_what_was_observed(): void
    {
        $this->signIn($this->alice);
        $loan = Loan::open($this->joint, [
            'name' => 'Prêt auto', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0, 'first_due_on' => '2026-02-05', 'followed_from' => null,
        ]);
        // The first instalment — 814,40 of principal and 41,67 of interest — is paid by a line of the joint account.
        $payment = $this->line($this->alice, $this->joint, '2026-02-05', -85607, 'PRLV SEPA CREDIT EXEMPLE ECHEANCE');
        $loan->match(LoanInstalment::query()->where('loan_id', $loan->id)->where('number', 1)->sole(), $payment);
        $loan->refresh()->addObservation($this->day('2026-05-31'), 589391);

        $file = $this->read();

        $this->assertCount(1, $file['loans']);
        $told = $file['loans'][0];
        $this->assertSame([
            'id' => $loan->id, 'account' => $this->jointAccount(), 'name' => 'Prêt auto', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05',
            'rate_milli_percent' => 5000, 'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => 85607, 'payment_given' => false, 'insurance_cents' => 0, 'fees_cents' => 0,
            'first_due_on' => '2026-02-05', 'followed_from' => null, 'ended_on' => null,
        ], array_diff_key($told, ['schedule' => true, 'observations' => true, 'history' => true]));
        $expected = [];
        foreach (self::SCHEDULE as $number => [$due, $principal, $interest, $left]) {
            $expected[] = [
                'number' => $number, 'due_on' => $due, 'principal_cents' => $principal, 'interest_cents' => $interest, 'insurance_cents' => 0, 'fees_cents' => 0,
                'balance_after_cents' => $left, 'source' => 'computed', 'payment_transaction_id' => $number === 1 ? $payment->id : null,
            ];
        }
        $this->assertSame($expected, array_map(fn (array $instalment) => array_diff_key($instalment, ['id' => true]), $told['schedule']));
        $this->assertCount(12, array_unique(array_column($told['schedule'], 'id')));
        $this->assertSame([['observed_on' => '2026-05-31', 'principal_cents' => 589391, 'by' => 'Alice Martin']], array_map(fn (array $seen) => array_diff_key($seen, ['id' => true]), $told['observations']));
        // Its decisions, as its page lists them: when, what, and the name of who decided.
        $this->assertSame([self::NOW], array_values(array_unique(array_column($told['history'], 'at'))));
        $this->assertSame(['Alice Martin'], array_values(array_unique(array_column($told['history'], 'by'))));
        $this->assertSame("constat saisi : 5\u{202F}893,91\u{00A0}€ au 31/05/2026", $told['history'][count($told['history']) - 1]['action']);
        $this->assertSame([['at', 'action', 'by']], array_values(array_unique(array_map(array_keys(...), $told['history']), SORT_REGULAR)));

        // A line that no longer pays — removed — is no longer named by the instalment.
        $payment->delete();
        $this->assertNull($this->read()['loans'][0]['schedule'][0]['payment_transaction_id']);
    }

    public function test_assets_recurring_expenses_and_alerts(): void
    {
        $this->signIn($this->alice);
        $house = Asset::open('Maison commune', AssetType::RealEstate, $this->day('2026-01-01'), true);
        $later = $house->addValuation($this->day('2026-03-01'), 31000000);
        $first = $house->addValuation($this->day('2026-01-01'), 30000000);
        $own = Asset::open('Assurance vie d’Alice', AssetType::LifeInsurance, $this->day('2026-02-01'), false);
        // 13,49 on the 5th of each month, four times: proposed as a subscription, with its alert.
        foreach (['2026-03-05', '2026-04-06', '2026-05-05', '2026-06-05'] as $day) {
            $last = $this->line($this->alice, $this->aliceCourant, $day, -1349, 'PRLV SEPA STREAMFLIX');
        }
        Detector::refresh($this->aliceCourant, $this->day('2026-06-15'));
        $recurrence = Recurrence::query()->sole();
        $alert = Alert::query()->sole();

        $file = $this->read();

        $assets = collect($file['assets'])->keyBy('id');
        $this->assertCount(2, $file['assets']);
        $this->assertSame([
            'id' => $house->id, 'name' => 'Maison commune', 'type' => 'real_estate', 'common' => true, 'followed_from' => '2026-01-01', 'ended_on' => null,
            'valuations' => [['id' => $first->id, 'valued_on' => '2026-01-01', 'value_cents' => 30000000], ['id' => $later->id, 'valued_on' => '2026-03-01', 'value_cents' => 31000000]],
        ], array_diff_key($assets[$house->id], ['history' => true]));
        $this->assertSame(['Alice Martin'], array_values(array_unique(array_column($assets[$house->id]['history'], 'by'))));
        $this->assertSame(['Assurance vie d’Alice', 'life_insurance', false, '2026-02-01', []], [
            $assets[$own->id]['name'], $assets[$own->id]['type'], $assets[$own->id]['common'], $assets[$own->id]['followed_from'], $assets[$own->id]['valuations'],
        ]);

        $account = ['id' => $this->aliceCourant->id, 'name' => 'Courant Alice'];
        $this->assertSame([[
            'id' => $recurrence->id, 'account' => $account, 'name' => 'Streamflix', 'label_key' => 'STREAMFLIX', 'amount_cents' => null,
            'frequency' => 'monthly', 'state' => 'proposed', 'fixed_charge' => false, 'subscription' => true, 'history' => [],
        ]], $file['recurrences']);
        $this->assertSame([[
            'id' => $alert->id, 'account' => $account, 'type' => 'subscription', 'occurred_on' => '2026-06-05', 'amount_cents' => -1349,
            'explanation' => "« Streamflix » revient à une fréquence mensuelle : 4 paiements de suite, le dernier de 13,49\u{00A0}€ le 05/06/2026. Montants à peu près constants. À confirmer ou à refuser.",
            'state' => 'open', 'decided_at' => null, 'decided_by' => null, 'transaction_id' => null, 'recurrence_id' => $recurrence->id, 'category' => null,
        ]], $file['alerts']);

        // Alice follows it as a fixed charge and a subscription: the decision is kept with her name.
        $recurrence->confirm(true, true);
        $file = $this->read();
        $this->assertSame(['confirmed', true, true], [$file['recurrences'][0]['state'], $file['recurrences'][0]['fixed_charge'], $file['recurrences'][0]['subscription']]);
        $this->assertSame([[self::NOW, 'Alice Martin']], array_map(fn (array $decision) => [$decision['at'], $decision['by']], $file['recurrences'][0]['history']));
        // Its payments count as fixed charges from then on, in this file as in the register.
        $this->assertTrue(collect($file['transactions'])->keyBy('id')[$last->id]['fixed_charge']);
    }

    /**
     * More records than are read at once: 451 lines of one account, each once, with its own history.
     */
    public function test_every_line_is_there_however_many_there_are(): void
    {
        $this->signIn($this->alice);
        $lines = [];
        for ($n = 1; $n <= 451; $n++) {
            $lines[] = ['booked_on' => '2026-01-01', 'amount_cents' => -$n, 'label' => 'En nombre '.$n];
        }
        $ids = Transaction::recordMany($this->aliceCourant, $lines);

        $told = $this->read()['transactions'];

        $this->assertCount(451, $told);
        $this->assertSame($this->sorted($ids), $this->sorted(array_column($told, 'id')));
        // -0,01 - 0,02 - … - 4,51 = -(451 × 452 ÷ 2) cents.
        $this->assertSame(-101926, array_sum(array_column($told, 'amount_cents')));
        foreach ($told as $line) {
            $this->assertSame(['En nombre '.-$line['amount_cents'], 'En nombre '.-$line['amount_cents'], 1, 'created'], [$line['label'], $line['original_label'], count($line['history']), $line['history'][0]['action']]);
        }
    }
}
