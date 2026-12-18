<?php

namespace Tests\Feature\Health;

use App\Enums\HealthPayer;
use App\Health\Coverage;
use App\Livewire\Dashboard;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Who reads what of a health refund (DF-016, AD-022, INV-18): a relation is seen by whoever sees
 * both lines, and by nobody else. A joint expense refunded on the private account of one member
 * shows the other member an expense that nothing refunds: no amount, no count, no identifier, no
 * state, no refusal, no proposal, no check of what is available and no total tells them otherwise.
 *
 * Every expected amount is worked out by hand in the comments.
 */
class HealthPrivacyTest extends HealthCase
{
    private const CLINIC = 'CARTE CLINIQUE DES ALPES';

    private const CPAM = 'VIR SEPA CPAM DU RHONE';

    private const MUTUAL = 'VIR SEPA MUTUELLE DES LACS';

    private Transaction $expense;

    private Transaction $private;

    private Reimbursement $hidden;

    /**
     * A clinic paid 100,00 from the joint account in May; the health insurance paid 70,00 back on
     * Alice's own account, and Alice set the one against the other.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->expense = $this->line($this->joint, '2026-05-04', -10000, self::CLINIC);
        $this->private = $this->line($this->courant, '2026-05-20', 7000, self::CPAM);
        $this->hidden = Reimbursement::attach($this->expense, $this->private, 7000, HealthPayer::HealthInsurance);
    }

    /** One line as the database holds it: to see that nobody else's act wrote on it. */
    private function stored(Transaction $line): string
    {
        return json_encode(DB::table('transactions')->where('id', $line->id)->first()).DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->get()->toJson();
    }

    public function test_a_private_refund_of_a_joint_expense_shows_nothing_to_the_other_member(): void
    {
        // Alice: 100,00 - 70,00 = 30,00 left.
        $this->assertSame([10000, 7000, 3000, 0, 'partial'], $this->read($this->expense));
        // Setting the refund wrote nothing on the joint line: not a version, not a date.
        $this->assertSame(['created'], DB::table('transaction_versions')->where('transaction_id', $this->expense->id)->pluck('action')->all());
        $this->assertSame($this->expense->created_at->toDateTimeString(), DB::table('transactions')->where('id', $this->expense->id)->value('updated_at'));

        // Bob reads the joint account: an expense of 100,00 that nothing refunds.
        $this->actingAs($this->bob);
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($this->expense));
        $this->assertSame(['paid' => 10000, 'refunded' => 0, 'remaining' => 10000, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0], $this->coverage()['totals']);
        // No relation, no payer, no refund that waits, nothing to choose from, no history.
        $this->assertSame([0, null, 0, null], [Reimbursement::query()->count(), Reimbursement::query()->find($this->hidden->id), HealthFollowup::query()->count(), Transaction::query()->find($this->private->id)]);
        $this->assertSame([[], [], []], [Coverage::refunds(), Coverage::relations($this->expense), Coverage::attachable($this->coverage()['rows'][0])]);
        $this->assertSame(0, Coverage::refunded(Transaction::query())->count());

        // His page, his dashboard: 100,00 left, and not a word, a figure or an identifier of the rest.
        $page = $this->page($this->bob)
            ->assertSeeInOrder(['Dépenses de santé payées', $this->euros('100,00'), 'Remboursements reçus', $this->euros('0,00'), 'Reste à charge actuel', $this->euros('100,00')])
            ->assertSeeInOrder([self::CLINIC, 'Compte commun', $this->euros('100,00'), $this->euros('0,00'), $this->euros('100,00'), 'non remboursée'])
            ->assertSee('Aucun remboursement n\'attend.', false)
            ->call('open', $this->expense->id)
            ->assertSee('Aucun remboursement n\'est associé à cette dépense.', false)->assertSee('Aucun remboursement disponible pour cette dépense.');
        foreach (['CPAM', 'partiellement', 'Assurance maladie', 'Courant Alice', $this->euros('30,00'), $this->euros('70,00'), $this->hidden->id, $this->private->id, 'à vérifier'] as $secret) {
            $page->assertDontSee($secret);
        }
        Livewire::actingAs($this->bob)->withQueryParams(['periode' => 'last-month'])->test(Dashboard::class)
            ->assertSeeInOrder(['Reste à charge santé', $this->euros('100,00')])->assertDontSee($this->euros('30,00'))->assertDontSee($this->euros('70,00'));
        Livewire::actingAs($this->alice)->withQueryParams(['periode' => 'last-month'])->test(Dashboard::class)
            ->assertSeeInOrder(['Reste à charge santé', $this->euros('30,00')]);

        // What he cannot see he cannot reach, whatever identifier is sent — and each refusal is "not found".
        foreach ([['undo', [$this->hidden->id]], ['attach', [$this->expense->id, $this->private->id, '10,00']], ['setPayer', [$this->private->id, 'mutual']], ['expect', [$this->private->id]], ['close', [$this->private->id]]] as [$action, $arguments]) {
            $this->page($this->bob)->call($action, ...$arguments)->assertNotFound();
        }
        $this->actingAs($this->bob);
        $this->assertStringContainsString('n’existe pas', $this->refusal(fn () => $this->hidden->undo()));
        $this->assertStringContainsString('doivent exister et vous être accessibles', $this->refusal(fn () => Reimbursement::attach($this->expense, $this->private, 1000)));
        $this->actingAs($this->alice);
        $this->assertSame([null, HealthPayer::HealthInsurance, [10000, 7000, 3000, 0, 'partial']], [$this->hidden->refresh()->undone_at, HealthFollowup::query()->findOrFail($this->private->id)->payer, $this->read($this->expense)]);
    }

    public function test_the_notice_of_a_dissociation_names_only_what_its_reader_sees(): void
    {
        // Bob cannot reach Alice's relation: no notice, no link, nothing of her refund (label, category, account).
        $this->page($this->bob)->call('undo', $this->hidden->id)->assertNotFound();
        // Alice undoes it: the notice names the category of her refund and leads to it, on her account.
        $this->private->categorise($this->category('health.care'));
        $this->page($this->alice)->call('undo', $this->hidden->id)->assertHasNoErrors()
            ->assertSee('le remboursement reste classé en « Santé ›')
            ->assertSeeHtml('/transactions?compte='.$this->courant->id.'&amp;libelle=CPAM%20DU%20RHONE')
            ->assertSet('noticeMore', 'Changer sa catégorie dans les opérations');
        // A relation of two joint lines, undone by Bob: what he reads is what he sees, and nothing of Alice's own account.
        $jointRefund = $this->line($this->joint, '2026-05-21', 2000, self::MUTUAL, 'health.care');
        $shared = Reimbursement::attach($this->expense, $jointRefund, 2000);
        $this->page($this->bob)->call('undo', $shared->id)->assertHasNoErrors()
            ->assertSeeHtml('/transactions?compte='.$this->joint->id.'&amp;')
            ->assertDontSeeHtml('compte='.$this->courant->id)->assertDontSee(self::CPAM)->assertDontSee('Courant Alice');
        // A refund deleted since: the notice says it is dissociated, and leads nowhere.
        $gone = $this->line($this->joint, '2026-05-22', 1000, self::MUTUAL, 'health.care');
        $relation = Reimbursement::attach($this->expense, $gone, 1000);
        $gone->delete();
        $this->page($this->alice)->call('undo', $relation->id)->assertHasNoErrors()->assertSee('Remboursement dissocié')->assertSet('noticeHref', null);
    }

    public function test_the_other_member_acts_on_the_joint_expense_as_if_nothing_were_set_against_it(): void
    {
        $privateBefore = $this->stored($this->private);

        // Bob corrects the joint expense, removes it, restores it: nothing is ever refused because of a relation he does not see.
        $this->actingAs($this->bob);
        $own = Transaction::query()->findOrFail($this->expense->id);
        $own->update(['amount_cents' => -9000]);
        $own->update(['amount_cents' => -10000, 'label' => self::CLINIC.' SEJOUR']);
        $own->delete();
        $own->restore();
        $own->update(['label' => self::CLINIC]);
        $this->assertSame([10000, 0, 10000, 0, 'none'], $this->read($this->expense));

        // 150,00 arrive on the joint account from the mutual insurance; Bob says it is a refund.
        $shared = $this->line($this->joint, '2026-05-25', 15000, self::MUTUAL, 'health.care');
        // What is proposed to him is worked out from what he sees: the clinic, 100,00 left.
        $proposed = collect(Coverage::refunds())->sole();
        $this->assertSame([$shared->id, 15000, 1, $this->expense->id, 10000, 10000, false], [$proposed['line']->id, $proposed['available'], $proposed['candidates'], $proposed['proposal']['line']->id, $proposed['proposal']['remaining'], $proposed['proposal']['amount'], $proposed['proposal']['exact']]);
        // He may set it up to what is left as he sees it — 100,00 —, and the refusal beyond says no other figure.
        $this->assertStringContainsString('Le reste à charge de cette dépense est de '.$this->euros('100,00'), $this->refusal(fn () => Reimbursement::attach($this->expense, $shared, 15000)));
        $this->travel(2)->minutes();
        $byBob = Reimbursement::attach($this->expense, $shared, 10000, HealthPayer::Mutual);
        $this->assertSame([10000, 10000, 0, 0, 'full'], $this->read($this->expense));
        $this->assertSame([[10000, 'Bob Martin', true]], array_map(fn (array $entry) => [$entry['relation']->amount_cents, $entry['relation']->author?->name, $entry['counts']], Coverage::relations($this->expense)));
        $this->page($this->bob)->assertSeeInOrder([self::CLINIC, $this->euros('100,00'), $this->euros('100,00'), $this->euros('0,00'), 'remboursée'])
            ->assertDontSee('supérieurs')->assertDontSee('à vérifier')->assertDontSee($this->euros('170,00'))->assertDontSee($this->euros('70,00'))->assertDontSee('CPAM');

        // Alice sees both refunds: 70,00 + 100,00 for 100,00 paid — 70,00 too many, said to her alone; nothing left.
        $this->actingAs($this->alice);
        $this->assertSame([10000, 17000, 0, 7000, 'full'], $this->read($this->expense));
        $this->assertSame(['Alice Martin', 'Bob Martin'], array_map(fn (array $entry) => $entry['relation']->author?->name, Coverage::relations($this->expense)));
        $this->page($this->alice)->assertSee('remboursements supérieurs à la dépense de '.$this->euros('70,00').' : à vérifier')
            ->assertSeeInOrder(['Remboursements reçus', $this->euros('170,00'), 'Dont '.$this->euros('70,00').' au-delà des dépenses : à vérifier']);
        // Nothing of hers was written by what Bob did.
        $this->assertSame($privateBefore, $this->stored($this->private));
        // She undoes her own; the relation Bob set is hers to read and to undo too: both lines are on joint accounts.
        $this->hidden->undo();
        $this->assertSame([10000, 10000, 0, 0, 'full'], $this->read($this->expense));
        $this->assertSame($byBob->id, Reimbursement::query()->active()->sole()->id);
    }

    public function test_a_joint_expense_takes_a_choice_of_category_only_from_a_refund_all_its_readers_see(): void
    {
        $versions = fn (Transaction $line): array => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->get()->map(fn (object $version) => [$version->action, $version->category_source, $version->user_id])->all();
        // Alice set her own refund against the joint clinic: her refund carries her choice, with its version; the clinic
        // carries no trace of it — what the dictionary said of it is all Bob reads there.
        $this->assertSame([['created', null, $this->alice->id], ['updated', 'manual', $this->alice->id]], $versions($this->private));
        $this->assertSame([['created', 'dictionary', $this->alice->id]], $versions($this->expense));
        $privateBefore = $this->stored($this->private);

        // 30,00 from the mutual insurance arrive on the joint account, and Bob sets them against the clinic: every reader of
        // the clinic sees that relation. What both lines are classified as becomes his choice, in his name.
        $this->actingAs($this->bob);
        $shared = $this->line($this->joint, '2026-05-25', 3000, self::MUTUAL);
        $this->assertSame(0, Reimbursement::attach($this->expense, $shared, 3000, HealthPayer::Mutual)->followed);
        $this->assertSame([['created', 'dictionary', $this->alice->id], ['updated', 'manual', $this->bob->id]], $versions($this->expense));
        $this->assertSame([['created', null, $this->bob->id], ['updated', 'manual', $this->bob->id]], $versions($shared));
        // He still reads nothing of Alice's refund — 100,00 − 30,00 = 70,00 left for him —, and wrote nothing on it.
        $this->assertSame([10000, 3000, 7000, 0, 'partial'], $this->read($this->expense));
        $this->assertSame($privateBefore, $this->stored($this->private));
        // Alice reads both: 100,00 − 70,00 − 30,00 = 0.
        $this->actingAs($this->alice);
        $this->assertSame([10000, 10000, 0, 0, 'full'], $this->read($this->expense));
    }

    public function test_what_is_proposed_to_each_member_is_worked_out_from_what_that_member_sees(): void
    {
        // 150,00 from the mutual insurance on the joint account, classified as health by Alice.
        $shared = $this->line($this->joint, '2026-05-25', 15000, self::MUTUAL, 'health.care');

        // Alice sees 30,00 left of the clinic: that is what is proposed to her.
        $forAlice = collect(Coverage::refunds())->sole();
        $this->assertSame([$shared->id, 1, 3000, 3000, false], [$forAlice['line']->id, $forAlice['candidates'], $forAlice['proposal']['remaining'], $forAlice['proposal']['amount'], $forAlice['proposal']['exact']]);
        $this->page($this->alice)->assertSeeInOrder(['Remboursements à associer', self::MUTUAL, '« '.self::CLINIC.' » du 04/05/2026', 'reste à charge '.$this->euros('30,00'), 'seule dépense compatible', 'Associer '.$this->euros('30,00')]);

        // Bob sees 100,00 left: that is what is proposed to him, and nothing tells him another figure exists.
        $this->actingAs($this->bob);
        $forBob = collect(Coverage::refunds())->sole();
        $this->assertSame([$shared->id, 1, 10000, 10000, false], [$forBob['line']->id, $forBob['candidates'], $forBob['proposal']['remaining'], $forBob['proposal']['amount'], $forBob['proposal']['exact']]);
        $this->page($this->bob)->assertSeeInOrder(['Remboursements à associer', self::MUTUAL, '« '.self::CLINIC.' » du 04/05/2026', 'reste à charge '.$this->euros('100,00'), 'Associer '.$this->euros('100,00')])
            ->assertDontSee($this->euros('30,00'))->assertDontSee('CPAM');
        // The refunds he may choose for the clinic: the joint one, up to 100,00 — never Alice's.
        $choices = Coverage::attachable($this->coverage()['rows'][0]);
        $this->assertSame([[$shared->id, 0, 10000]], array_map(fn (array $choice) => [$choice['line']->id, $choice['already'], $choice['most']], $choices));
    }

    public function test_a_sum_received_that_waits_unclassified_is_shown_to_those_who_see_its_account_only(): void
    {
        // Two sums that nobody classified, whose labels name a payer: 25,00 on Alice's own account, 10,00 on the joint account.
        $own = $this->line($this->courant, '2026-05-22', 2500, 'VIR SEPA MGEN');
        $shared = $this->line($this->joint, '2026-05-23', 1000, 'VIR SEPA AMELI');
        $stored = [$this->stored($own), $this->stored($shared), DB::table('health_followups')->count()];

        // Alice sees both wait, each proposed for the clinic, of which she sees 30,00 left.
        $this->assertSame(['VIR SEPA AMELI' => 1000, 'VIR SEPA MGEN' => 2500], $this->waiting());
        $this->assertSame([['none', 3000, 1000], ['none', 3000, 2500]], array_map(fn (array $row) => [$row['classified'], $row['proposal']['remaining'], $row['proposal']['amount']], Coverage::refunds()));

        // Bob sees the one of the joint account, proposed for the clinic as he sees it — 100,00 left —, and nothing of the other:
        // not in what waits, not among the refunds to choose from, not on his page, not by its identifier.
        $this->actingAs($this->bob);
        $forBob = collect(Coverage::refunds())->sole();
        $this->assertSame([$shared->id, 'none', 10000, 1000], [$forBob['line']->id, $forBob['classified'], $forBob['proposal']['remaining'], $forBob['proposal']['amount']]);
        $this->assertSame([[$shared->id, 'none', 0, 1000]], array_map(fn (array $choice) => [$choice['line']->id, $choice['classified'], $choice['already'], $choice['most']], Coverage::attachable($this->coverage()['rows'][0])));
        $this->page($this->bob)->assertSeeInOrder(['Remboursements à associer', 'VIR SEPA AMELI', 'non classée — sera classée en Santé une fois associée', 'sans doute : Assurance maladie', 'Associer '.$this->euros('10,00')])
            ->assertDontSee('MGEN')->assertDontSee('CPAM')->assertDontSee($this->euros('25,00'))->assertDontSee($own->id);
        $this->page($this->bob)->call('attach', $this->expense->id, $own->id, '10,00')->assertNotFound();
        $this->page($this->bob)->call('setPayer', $own->id, 'mutual')->assertNotFound();
        $this->actingAs($this->bob);
        $this->assertStringContainsString('doivent exister et vous être accessibles', $this->refusal(fn () => Reimbursement::attach($this->expense, $own, 1000)));
        // The home page counts what each page lists: two for Alice, one for Bob, whatever the accounts ticked.
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeHtml('<span class="count hot">2</span>Remboursements de santé à associer</a>');
        Livewire::actingAs($this->alice)->withQueryParams(['comptes' => $this->joint->id])->test(Dashboard::class)->assertSeeHtml('<span class="count hot">2</span>Remboursements de santé à associer</a>');
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeHtml('<span class="count hot">1</span>Remboursements de santé à associer</a>');
        // Someone of another household and an administrator see neither.
        foreach ([$this->carol, $this->admin] as $other) {
            $this->actingAs($other);
            $this->assertSame([], Coverage::refunds());
            Livewire::actingAs($other)->test(Dashboard::class)->assertDontSeeHtml('<span class="count hot">1</span>Remboursements de santé à associer')->assertDontSeeHtml('<span class="count hot">2</span>Remboursements de santé à associer');
        }
        // Showing them wrote nothing, for anybody.
        $this->assertSame($stored, [$this->stored($own), $this->stored($shared), DB::table('health_followups')->count()]);
    }

    public function test_the_refunds_of_an_expense_are_read_through_the_access_filter_whatever_is_asked(): void
    {
        // The widest question a caller could ask: every line of the register, whoever sees it.
        $everyLine = fn () => Transaction::withoutGlobalScope(VisibleToCurrentUser::class);

        // Alice, who sees both lines, is told what was refunded of the clinic: 70,00.
        $this->assertSame([$this->expense->id => 7000], Coverage::refunded($everyLine())->all());
        // Bob sees the joint expense and not the refund received on Alice's account: asked directly — about that
        // expense, about what he sees, or about every line there is —, the function gives him no amount.
        $this->actingAs($this->bob);
        foreach ([Transaction::query()->whereKey($this->expense->id), Transaction::query(), $everyLine()] as $asked) {
            $this->assertSame([], Coverage::refunded($asked)->all());
        }

        // The lines of a relation are filtered twice over, so no answer could tell whether the relations themselves
        // are read through the filter: the query is read instead. Both lines of each relation must be on accounts the
        // reader sees, by the filter of the relation itself — whatever the caller asks, whatever else narrows the answer.
        DB::flushQueryLog();
        DB::enableQueryLog();
        Coverage::refunded($everyLine());
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "reimbursements"'))->values();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        foreach (['expense_id', 'refund_id'] as $side) {
            $this->assertStringContainsString('"reimbursements"."'.$side.'" in (select "transactions"."id" from "transactions" where "transactions"."account_id" in (select "id" from "accounts" where', $queries[0]);
        }
    }

    public function test_other_households_administrators_and_visitors_see_and_reach_nothing(): void
    {
        // A refund of Alice's own expense as well, on her two private accounts: nobody else reads it, Bob included.
        $own = $this->line($this->courant, '2026-04-07', -4000, 'CARTE PHARMACIE DU PARC');
        $ownRefund = $this->line($this->second, '2026-04-21', 2500, self::MUTUAL);
        $mine = Reimbursement::attach($own, $ownRefund, 2500, HealthPayer::Mutual);
        // And a refund that waits on the joint account.
        $waiting = $this->line($this->joint, '2026-05-25', 1000, 'VIR SEPA AMELI', 'health.care');
        $this->assertSame([14000, 9500, 4500], array_values(array_slice($this->coverage()['totals'], 0, 3)));

        $this->actingAs($this->bob);
        $this->assertSame([[10000, 0, 10000], null, 0], [array_values(array_slice($this->coverage()['totals'], 0, 3)), $this->read($own), Reimbursement::query()->count()]);
        $this->assertSame(['VIR SEPA AMELI' => 1000], $this->waiting());

        foreach ([$this->carol, $this->admin] as $other) {
            $this->actingAs($other);
            $this->assertSame([[], ['paid' => 0, 'refunded' => 0, 'remaining' => 0, 'excess' => 0, 'expected' => 0, 'closed_count' => 0, 'closed_remaining' => 0]], [$this->coverage()['rows'], $this->coverage()['totals']]);
            $this->assertSame([[], 0, 0, []], [Coverage::refunds(), Reimbursement::query()->count(), HealthFollowup::query()->count(), Coverage::relations($this->expense)]);
            $page = $this->page($other, ['detail' => $this->expense->id, 'comptes' => $this->joint->id.','.$this->courant->id]);
            foreach (['CLINIQUE', 'CPAM', 'MUTUELLE', 'AMELI', 'PHARMACIE', 'Compte commun', 'Courant Alice', $this->euros('100,00'), $this->euros('70,00'), $this->euros('30,00'), $this->expense->id, $this->hidden->id] as $secret) {
                $page->assertDontSee($secret);
            }
            $this->page($other)->call('open', $this->expense->id)->assertOk()->assertDontSee('Remboursements de «');
            foreach ([
                ['attach', [$this->expense->id, $waiting->id, '10,00']], ['attach', [$own->id, $ownRefund->id, '1,00']], ['undo', [$this->hidden->id]], ['undo', [$mine->id]],
                ['setPayer', [$waiting->id, 'other']], ['expect', [$this->expense->id]], ['close', [$this->expense->id]], ['reopen', [$this->expense->id]],
            ] as [$action, $arguments]) {
                $this->page($other)->call($action, ...$arguments)->assertNotFound();
            }
            Livewire::actingAs($other)->withQueryParams(['periode' => 'last-month', 'comptes' => $this->joint->id])->test(Dashboard::class)
                ->assertDontSee($this->euros('100,00'))->assertDontSee($this->euros('30,00'));
            $this->actingAs($other)->get('/sante?detail='.$this->expense->id)->assertOk()->assertDontSee('CLINIQUE');
        }
        // Carol has an account: her page is empty of them; the administrator has none.
        $this->page($this->carol)->assertSee('Aucune dépense classée en Santé sur cette période.')->assertSee('Aucun remboursement n\'attend.', false);
        $this->page($this->admin)->assertSee('Aucun compte à suivre.');
        // Being an administrator of the installation changes nothing, with or without a household.
        $inHousehold = User::factory()->admin()->inHousehold($this->household)->create();
        $this->actingAs($inHousehold);
        $this->assertSame([[10000, 0, 10000, 0, 'none'], null, 0], [$this->read($this->expense), $this->read($own), Reimbursement::query()->count()]);

        // Nothing was changed by any of them.
        $this->actingAs($this->alice);
        $this->assertSame([2, 0], [Reimbursement::query()->active()->count(), DB::table('health_followups')->where(fn ($said) => $said->whereNotNull('closed_at')->orWhereNotNull('expected_cents'))->count()]);

        // A visitor is sent to the sign-in page; without anybody signed in, nothing is read and nothing is written.
        $this->app['auth']->forgetGuards();
        $this->get('/sante')->assertRedirect('/login');
        $this->assertSame([0, 0, []], [Reimbursement::query()->count(), HealthFollowup::query()->count(), $this->coverage()['rows']]);
        $this->expectException(AuthorizationException::class);
        Reimbursement::attach($this->expense, $waiting, 1000);
    }
}
