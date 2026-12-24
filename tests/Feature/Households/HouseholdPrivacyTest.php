<?php

namespace Tests\Feature\Households;

use App\Imports\CsvProfile;
use App\Livewire\Accounts;
use App\Livewire\Alerts;
use App\Livewire\Categories;
use App\Livewire\Health;
use App\Livewire\Loans;
use App\Livewire\Recurrences;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Category;
use App\Models\HealthFollowup;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Recurrence;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\TransactionVersion;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * DF-016, INV-18 around a change of household (AD-024, A1 and A3): the administrator who makes it
 * is shown nothing of what it settles and gains no right; who leaves reaches nothing of the
 * household any more, whatever they wrote there; who arrives reads the whole history of the joint
 * accounts and nothing private — and their own private data stays theirs alone.
 */
class HouseholdPrivacyTest extends HouseholdCase
{
    private const LOAN = [
        'name' => 'Prêt du foyer', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
        'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0,
        'first_due_on' => '2026-02-05', 'followed_from' => null,
    ];

    /** The page of the administrator as it reads once a person was moved, without what names one rendering of it. */
    private function shown(Testable $page): string
    {
        return (string) preg_replace('/ wire:(id|key)="[^"]*"/', '', $page->html());
    }

    /**
     * The lines the journal of administration received since $after: author, person concerned, action, detail.
     *
     * @return list<array<int, mixed>>
     */
    private function journal(int $after): array
    {
        return DB::table('admin_actions')->where('id', '>', $after)->orderBy('id')->get()
            ->map(fn (object $entry) => [$entry->actor_id, $entry->subject_id, $entry->action, $entry->details])->all();
    }

    /** A statement of three lines a person imports on an account; left as a draft unless confirmed. */
    private function import(User $author, Account $account, string $filename, bool $confirmed): Import
    {
        $this->signIn($author);
        $import = Import::start($account, $filename, "Date;Libellé;Montant\r\n02/02/2026;PRLV LOYER IMPORT;-700,00\r\n05/02/2026;CB CAFE IMPORT;-1,20\r\n06/02/2026;VIR SALAIRE IMPORT;2 500,00\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));
        if ($confirmed) {
            $import->confirm();
        }

        return $import;
    }

    /**
     * How much of the two joint accounts of the Martin household, and of what hangs on them, a person reaches.
     *
     * @return array<string, int>
     */
    private function reach(User $reader): array
    {
        $this->signIn($reader);
        $joint = [$this->joint->id, $this->jointSavings->id];
        $lines = DB::table('transactions')->whereIn('account_id', $joint)->select('id');

        return [
            'accounts' => Account::query()->whereKey($joint)->count(),
            'lines' => Transaction::withTrashed()->whereIn('account_id', $joint)->count(),
            'versions' => TransactionVersion::query()->whereIn('account_id', $joint)->count(),
            'transfers' => Transfer::query()->whereIn('id', DB::table('transactions')->whereIn('account_id', $joint)->whereNotNull('transfer_id')->select('transfer_id'))->count(),
            'recurrences' => Recurrence::query()->whereIn('account_id', $joint)->count(),
            'alerts' => Alert::query()->whereIn('account_id', $joint)->count(),
            'loans' => Loan::query()->whereIn('account_id', $joint)->count(),
            'instalments' => LoanInstalment::query()->whereIn('loan_id', DB::table('loans')->whereIn('account_id', $joint)->select('id'))->count(),
            'follow-ups' => HealthFollowup::query()->whereIn('transaction_id', $lines)->count(),
            'refunds' => Reimbursement::query()->whereIn('expense_id', $lines)->count(),
            'imports' => Import::query()->whereIn('account_id', $joint)->count(),
            'import rows' => ImportRow::query()->whereIn('import_id', DB::table('imports')->whereIn('account_id', $joint)->select('id'))->count(),
            'categories' => Category::query()->where('household_id', $this->martin->id)->count(),
        ];
    }

    public function test_the_administrator_is_shown_the_same_whether_or_not_anything_was_settled(): void
    {
        // Bob has nothing but two empty accounts: he is moved to the Durand household, then back.
        $journal = (int) DB::table('admin_actions')->max('id');
        $plain = $this->move($this->bob, $this->durand)->assertHasNoErrors();
        $written = $this->journal($journal);
        $this->move($this->bob, $this->martin)->assertHasNoErrors();

        // He then ties his own accounts to the joint ones in every way there is: a certain transfer, a supposed one,
        // a health refund, lines in categories the household made, a sub-category of his own — and leaves one of his
        // accounts archived, a line removed and a category out of service, which a person could no longer write on.
        $this->signIn($this->bob);
        Transfer::link($this->line($this->bob, $this->joint, '2026-03-01', -50000, 'VIR VERS BOB'), $this->line($this->bob, $this->bobCourant, '2026-03-01', 50000, 'VIR DU COMMUN'), confirmed: true);
        Transfer::link($this->line($this->bob, $this->joint, '2026-03-04', -1200, 'VIR EPARGNE BOB'), $this->line($this->bob, $this->bobLivret, '2026-03-04', 1200, 'VIR RECU EPARGNE'), confirmed: false);
        Transfer::link($this->line($this->bob, $this->joint, '2026-03-06', -30000, 'VIR EPARGNE COMMUNE'), $this->line($this->bob, $this->jointSavings, '2026-03-06', 30000, 'VIR DU COMPTE COMMUN'), confirmed: true);
        $clinic = $this->line($this->alice, $this->joint, '2026-03-10', -10000, 'CARTE CLINIQUE DES LILAS', $this->common('health.care'));
        $this->signIn($this->bob);
        Reimbursement::attach($clinic, $this->line($this->bob, $this->bobCourant, '2026-03-25', 7000, 'VIR CPAM PARIS'), 7000);
        $made = $this->custom($this->martin, 'Bricolage');
        $this->line($this->bob, $this->bobCourant, '2026-04-02', -3500, 'CARTE QUINCAILLERIE', $made);
        $this->line($this->bob, $this->bobLivret, '2026-04-03', -900, 'CARTE MONOPRIX')->delete();
        DB::table('categories')->where('id', $made->id)->update(['archived_at' => '2026-05-01 09:00:00']);
        DB::table('accounts')->where('id', $this->bobLivret->id)->update(['archived_at' => '2026-05-02 09:00:00']);
        $versions = [DB::table('transaction_versions')->max('id'), DB::selectOne('select last_value from transaction_versions_id_seq')->last_value];

        $journal = (int) DB::table('admin_actions')->max('id');
        $settled = $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // It did settle: of his three transfers, the supposed one was dropped, the one between the joint accounts kept
        // and the mixed one split in two; the refund was set free; the category was copied.
        $this->assertSame(3, DB::table('transfers')->count());
        $this->assertSame(1, DB::table('transfers')->where('created_by', $this->bob->id)->count());
        $this->assertSame(1, DB::table('reimbursements')->whereNotNull('undone_at')->count());
        $this->assertSame(1, DB::table('categories')->where('user_id', $this->bob->id)->count());
        // And the administrator read the very same page, and the journal received the very same lines: who was
        // moved, from where to where, and that the members of the household joined were told. No count, no hint.
        $this->assertSame($this->shown($plain), $this->shown($settled));
        $this->assertSame($written, $this->journal($journal));
        $this->assertSame([
            [$this->admin->id, $this->bob->id, 'household_changed', '« Foyer Martin » → « Foyer Durand »'],
            [$this->admin->id, $this->carol->id, 'household_member_added', 'bob a rejoint le foyer « Foyer Durand »'],
        ], $written);
        $settled->assertDontSee('Courant Bob')->assertDontSee('Compte commun')->assertDontSee('CPAM')->assertDontSee('VIR')->assertDontSee('Bricolage')
            ->assertDontSee('500,00')->assertDontSee('70,00')->assertDontSee('virement')->assertDontSee('remboursement');
        // Nothing was written in a history, not even to be taken back: no version was numbered.
        $this->assertSame($versions, [DB::table('transaction_versions')->max('id'), DB::selectOne('select last_value from transaction_versions_id_seq')->last_value]);

        // The administrator gained nothing: no account, no line, no transfer, no refund, no category of anybody;
        // and nothing that was settled bears their name.
        $this->signIn($this->admin);
        $this->assertSame(
            [0, 0, 0, 0, 0, 0],
            [Account::query()->count(), Transaction::withTrashed()->count(), TransactionVersion::query()->count(), Transfer::query()->count(), Reimbursement::query()->count(), Category::query()->whereNull('user_id')->count()],
        );
        $this->assertSame(0, DB::table('transfers')->where('created_by', $this->admin->id)->count());
        $this->assertSame(0, DB::table('reimbursements')->whereNotNull('undone_by')->count());
        $this->assertSame(0, DB::table('categories')->where('user_id', $this->admin->id)->whereNull('code')->count());
        foreach (['/', '/comptes', '/transactions', '/virements', '/sante', '/categories'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('Courant Bob')->assertDontSee('Compte commun')->assertDontSee('CPAM')->assertDontSee('VIR DU COMMUN')->assertDontSee('Bricolage');
        }
    }

    public function test_who_left_reaches_nothing_of_the_household_whatever_they_wrote_there(): void
    {
        // Bob writes on the joint accounts like any member: a gym paid each month, which he follows as a fixed charge;
        // a transfer to the joint savings; a statement he imports, another he leaves as a draft; a loan; a refund of
        // the mutual insurance he sets against a joint expense, and what he expects of it; a category he makes.
        foreach (['2026-02-05', '2026-03-05', '2026-04-05', '2026-05-05', '2026-06-05'] as $day) {
            $gym = $this->line($this->bob, $this->joint, $day, -2990, 'PRLV SALLE DE GYM');
        }
        $this->signIn($this->bob);
        Detector::refresh($this->joint);
        $recurrence = Recurrence::query()->sole();
        $recurrence->confirm(fixedCharge: true, subscription: false);
        $transfer = Transfer::link($this->line($this->bob, $this->joint, '2026-03-06', -30000, 'VIR EPARGNE COMMUNE'), $this->line($this->bob, $this->jointSavings, '2026-03-06', 30000, 'VIR DU COMPTE COMMUN'), confirmed: true);
        $import = $this->import($this->bob, $this->joint, 'releve-commun.csv', confirmed: true);
        $draft = $this->import($this->bob, $this->joint, 'releve-brouillon.csv', confirmed: false);
        $loan = Loan::open($this->joint, self::LOAN);
        $clinic = $this->line($this->alice, $this->joint, '2026-03-10', -10000, 'CARTE CLINIQUE DES LILAS', $this->common('health.care'));
        $mutual = $this->line($this->bob, $this->joint, '2026-03-28', 1000, 'VIR MUTUELLE COMMUNE');
        $this->signIn($this->bob);
        $relation = Reimbursement::attach($clinic, $mutual, 1000);
        HealthFollowup::expect($clinic, 2000);
        $made = $this->custom($this->martin, 'Bricolage');
        $alert = DB::table('alerts')->where('account_id', $this->joint->id)->orderBy('id')->first();
        $this->assertNotNull($alert);

        // He reaches all of it — 12 lines on 2 accounts, 12 instalments, the 60 initial categories and one more — and
        // so do the others, but for his draft and for the transfer, which only who declared it sees.
        $his = $this->reach($this->bob);
        $this->assertSame([], array_keys($his, 0, true));
        $this->assertSame(
            ['accounts' => 2, 'lines' => 12, 'transfers' => 1, 'recurrences' => 1, 'loans' => 1, 'instalments' => 12, 'follow-ups' => 1, 'refunds' => 1, 'imports' => 2, 'categories' => 61],
            array_intersect_key($his, array_flip(['accounts', 'lines', 'transfers', 'recurrences', 'loans', 'instalments', 'follow-ups', 'refunds', 'imports', 'categories'])),
        );
        $hers = $this->reach($this->alice);
        $this->assertSame(array_merge($his, ['transfers' => 0, 'imports' => 1, 'import rows' => 3]), $hers);
        $this->assertSame($hers, $this->reach($this->chloe));
        // In the page itself, after the menu: « Accès rapide aux comptes » says the name too, and must not be what answers.
        $this->actingAs($this->bob->refresh())->get('/comptes')->assertOk()->assertSeeInOrder(['<main', 'Compte commun'], false);
        $this->get('/transactions')->assertOk()->assertSee('SALLE DE GYM');
        $this->get('/credits')->assertOk()->assertSee('Prêt du foyer');

        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // Nothing of it is his to read any more, not even what he wrote, declared, imported or decided…
        $this->assertSame(array_fill_keys(array_keys($his), 0), $this->reach($this->bob));
        // …and the members read what they read: the transfer between the two joint accounts is now Alice's to undo,
        // who holds the account money left from.
        $this->assertSame(array_merge($hers, ['transfers' => 1]), $this->reach($this->alice));
        $this->assertSame($hers, $this->reach($this->chloe));

        // No page shows him any of it.
        $this->actingAs($this->bob->refresh());
        foreach (['/', '/comptes', '/transactions', '/virements', '/imports', '/categories', '/analyses', '/charges', '/alertes', '/sante', '/credits'] as $path) {
            $page = $this->get($path)->assertOk();
            foreach (['Compte commun', 'Épargne commune', 'SALLE DE GYM', 'CLINIQUE DES LILAS', 'MUTUELLE COMMUNE', 'VIR EPARGNE COMMUNE', 'LOYER IMPORT', 'releve-', 'Prêt du foyer', 'Bricolage', 'Alice Martin'] as $theirs) {
                $page->assertDontSee($theirs);
            }
        }
        foreach ([$import->id, $draft->id] as $id) {
            $this->get('/imports/'.$id)->assertNotFound();
        }
        // And an identifier he kept names nothing: the answer is the one given for what never existed.
        $as = fn (string $component): Testable => Livewire::actingAs($this->bob->refresh())->test($component);
        foreach ([
            [Accounts::class, 'startReconciling', $this->joint->id], [Accounts::class, 'startEditing', $this->joint->id], [Accounts::class, 'startHandingOver', $this->joint->id],
            [Transactions::class, 'startEditing', $gym->id], [Transactions::class, 'remove', $gym->id], [Transactions::class, 'markFixed', $gym->id, true],
            [Transactions::class, 'categorise', $gym->id, $this->common('leisure.sport', $this->durand)->id], [Transactions::class, 'categorise', $gym->id, $this->common('leisure.sport')->id],
            [Transfers::class, 'dissolve', $transfer->id], [Transfers::class, 'confirm', $transfer->id],
            [Recurrences::class, 'stop', $recurrence->id], [Recurrences::class, 'reject', $recurrence->id], [Recurrences::class, 'startEditing', $recurrence->id],
            [Alerts::class, 'decide', $alert->id, 'handled'],
            [Loans::class, 'end', $loan->id], [Loans::class, 'startEditing', $loan->id], [Loans::class, 'recalculate', $loan->id],
            [Health::class, 'undo', $relation->id], [Health::class, 'expect', $clinic->id], [Health::class, 'close', $clinic->id],
            [Categories::class, 'startRenaming', $made->id], [Categories::class, 'archive', $made->id], [Categories::class, 'archive', $this->common('food')->id],
        ] as $call) {
            $as($call[0])->call($call[1], ...array_slice($call, 2))->assertNotFound();
        }
        $as(Health::class)->call('attach', $clinic->id, $this->line($this->bob, $this->bobCourant, '2026-04-01', 500, 'VIR CPAM PARIS')->id, '5,00')->assertNotFound();
        // A line of his own takes no category of the household he left, and moves to no account of it.
        $own = $this->line($this->bob, $this->bobCourant, '2026-04-02', -1500, 'CARTE DIVERS');
        $as(Transactions::class)->call('categorise', $own->id, $this->common('food.groceries')->id)->assertNotFound();
        $as(Transactions::class)->call('startEditing', $own->id)->set('edit.account', $this->joint->id)->call('save')
            ->assertHasErrors(['edit.account' => 'Choisissez un compte en service.']);
        // Nor does he enter a line there, alone or as the other half of a transfer: for him the account is none.
        $entry = ['type' => 'expense', 'on' => '2026-06-01', 'account' => $this->joint->id, 'to' => '', 'amount' => '1,00', 'label' => 'ESSAI'];
        $as(Transactions::class)->set('entry', $entry)->call('add')->assertHasErrors(['entry.account' => 'Choisissez un compte en service.']);
        $as(Transactions::class)->set('entry', ['type' => 'transfer', 'account' => $this->bobCourant->id, 'to' => $this->joint->id] + $entry)->call('add')
            ->assertHasErrors(['entry.to' => 'Choisissez un compte en service.']);
        $this->assertSame($this->bobCourant->id, DB::table('transactions')->where('id', $own->id)->value('account_id'));
        $this->assertSame(0, DB::table('transactions')->where('label', 'ESSAI')->count());

        // Nothing he tried wrote anything.
        $this->assertSame(array_merge($hers, ['transfers' => 1]), $this->reach($this->alice));
        $this->assertSame([$this->alice->id, $this->martin->id, null], array_values((array) DB::table('accounts')->where('id', $this->joint->id)->first(['owner_id', 'household_id', 'archived_at'])));
    }

    public function test_who_arrives_reads_the_whole_history_of_the_joint_accounts_and_nothing_private(): void
    {
        // The Durand household before him: a joint account with its lines since January, a loan, and what Carol keeps for herself.
        $carolCourant = Account::factory()->ownedBy($this->carol)->opening(50000, '2025-12-31')->create(['name' => 'Courant Carol']);
        $rent = $this->line($this->carol, $this->durandJoint, '2026-01-05', -80000, 'PRLV LOYER DURAND', $this->common('housing.rent', $this->durand));
        $this->line($this->carol, $this->durandJoint, '2026-01-28', 250000, 'VIR SALAIRE CAROL');
        $rent->update(['amount_cents' => -82000]);
        $secret = $this->line($this->carol, $carolCourant, '2026-02-02', -4500, 'CARTE LIBRAIRIE SECRETE');
        $this->signIn($this->carol);
        Loan::open($this->durandJoint, self::LOAN);
        // And what Bob keeps for himself.
        $this->line($this->bob, $this->bobCourant, '2026-02-10', -6000, 'CARTE CADEAU SURPRISE', $this->common('shopping.gifts'));
        $carolSees = fn (): array => [$this->flowsSeenBy($this->carol), Account::query()->orderBy('name')->pluck('name')->all(), Transaction::query()->count(), Category::query()->count()];
        $before = $carolSees();
        // 2 500,00 received, 820,00 and 45,00 spent: what Carol reads of 2026.
        $this->assertSame([$this->flows(income: 250000, expense: -86500), ['Commun Durand', 'Courant Carol'], 3, 60], $before);

        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // Bob reads the joint account whole: its lines from before he came, each with its history, its balance, its loan
        // and the categories of the household; and he writes on it.
        $this->signIn($this->bob);
        $this->assertSame(['Commun Durand', 'Courant Bob', 'Livret Bob'], Account::query()->orderBy('name')->pluck('name')->all());
        $this->assertSame([-82000, 250000], Transaction::query()->where('account_id', $this->durandJoint->id)->orderBy('booked_on')->pluck('amount_cents')->all());
        $this->assertSame([-80000, -80000, -82000], TransactionVersion::query()->where('transaction_id', $rent->id)->orderBy('id')->pluck('amount_cents')->all());
        $this->assertSame(168000, Account::query()->findOrFail($this->durandJoint->id)->balanceOn($this->day('2026-06-15')));
        $this->assertSame([12, 60], [LoanInstalment::query()->count(), Category::query()->where('household_id', $this->durand->id)->count()]);
        $this->assertSame('Logement › Loyer et charges', Transaction::query()->findOrFail($rent->id)->category?->path());
        $this->actingAs($this->bob)->get('/transactions')->assertOk()->assertSee('LOYER DURAND')->assertSee('SALAIRE CAROL')->assertDontSee('LIBRAIRIE SECRETE');
        $this->get('/credits')->assertOk()->assertSee('Prêt du foyer');
        $this->line($this->bob, $this->durandJoint, '2026-06-10', -2000, 'CARTE MARCHE');
        // Nothing of what Carol keeps for herself.
        $this->signIn($this->bob);
        $this->assertSame([0, 0, 0], [Account::query()->whereKey($carolCourant->id)->count(), Transaction::withTrashed()->where('account_id', $carolCourant->id)->count(), TransactionVersion::query()->where('transaction_id', $secret->id)->count()]);
        $this->get('/comptes')->assertOk()->assertDontSee('Courant Carol');
        Livewire::actingAs($this->bob)->test(Transactions::class)->call('startEditing', $secret->id)->assertNotFound();

        // Carol, and those he left, read nothing of his: his accounts, his lines, the categories that are his alone. What she
        // reads changed by the 20,00 he has since spent from the joint account, and by nothing else.
        $this->assertSame([$this->flows(income: 250000, expense: -88500), ['Commun Durand', 'Courant Carol'], 4, 60], $carolSees());
        foreach ([$this->carol, $this->alice, $this->chloe] as $other) {
            $this->signIn($other);
            $this->assertSame(
                [0, 0, 0],
                [Account::query()->whereKey([$this->bobCourant->id, $this->bobLivret->id])->count(), Transaction::withTrashed()->where('label', 'CARTE CADEAU SURPRISE')->count(), Category::query()->where('user_id', $this->bob->id)->count()],
            );
            $this->actingAs($other)->get('/transactions')->assertOk()->assertDontSee('CADEAU SURPRISE');
            $this->get('/comptes')->assertOk()->assertDontSee('Courant Bob')->assertDontSee('Livret Bob');
        }
        // She is told that he joined, as every member is.
        $this->assertSame(
            [[$this->carol->id, 'household_member_added', 'bob a rejoint le foyer « Foyer Durand »']],
            DB::table('admin_actions')->where('action', 'household_member_added')->get()->map(fn (object $entry) => [$entry->subject_id, $entry->action, $entry->details])->all(),
        );
    }
}
