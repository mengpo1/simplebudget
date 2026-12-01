<?php

namespace Tests\Feature\Transactions;

use App\Finance\Flows;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Transfers between lines that exist already (AD-012; docs/FINANCE.md R-05, R-06): suspected
 * transfers confirmed or dismissed, two lines tied, a one-line transfer declared, completed,
 * undone. A suspected transfer stays ordinary; nothing shows a line the reader cannot see.
 */
class TransfersPageTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    private Account $bobPrivate;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create();
        $this->bob = User::factory()->inHousehold($household)->create();
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function page(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transfers::class);
    }

    private function line(User $author, Account $account, int $cents, string $on, string $label): Transaction
    {
        $this->actingAs($author);

        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on, 'label' => $label]);
    }

    /**
     * @return array<string, int>
     */
    private function flows(User $reader): array
    {
        $this->actingAs($reader);

        return Flows::between(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
    }

    public function test_a_suspected_transfer_is_confirmed_or_dismissed_by_its_author(): void
    {
        $out = $this->line($this->alice, $this->courant, -30000, '2026-02-05', 'VIR VERS LIVRET');
        $in = $this->line($this->alice, $this->livret, 30000, '2026-02-06', 'VIR RECU');
        $other = $this->line($this->alice, $this->courant, -5000, '2026-02-07', 'VIR VERS JOINT');
        $otherIn = $this->line($this->alice, $this->joint, 5000, '2026-02-07', 'VIR RECU DE ALICE');
        $first = Transfer::link($out, $in, confirmed: false);
        $second = Transfer::link($other, $otherIn, confirmed: false);

        // Suspected: still an expense and an income for everybody.
        $this->assertSame(['income' => 35000, 'expense' => -35000, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows($this->alice));
        $this->assertSame(5000, $this->flows($this->bob)['income']);
        // Only their author is told about them.
        $this->page($this->alice)->assertSee('VIR VERS LIVRET')->assertSee('VIR RECU DE ALICE');
        $this->page($this->bob)->assertSee('Aucun virement supposé')->assertDontSee('VIR RECU DE ALICE')->assertDontSee('Courant Alice');
        foreach (['confirm', 'dissolve'] as $action) {
            $this->page($this->bob)->call($action, $second->id)->assertNotFound();
        }

        $this->page($this->alice)->call('confirm', $first->id)->assertHasNoErrors()->assertDontSee('VIR VERS LIVRET')->assertSee('VIR VERS JOINT');
        $this->page($this->alice)->call('dissolve', $second->id)->assertHasNoErrors()->assertSee('Aucun virement supposé');

        // Confirmed: 300,00 stop counting. Dismissed: the two lines of 50,00 stay what they were.
        $this->assertSame(['income' => 5000, 'expense' => -5000, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows($this->alice));
        $this->assertSame([[$first->id, true]], DB::table('transfers')->get()->map(fn (object $t) => [$t->id, $t->confirmed_at !== null])->all());
        $this->assertSame(2, DB::table('transactions')->whereNull('transfer_id')->whereNull('deleted_at')->count());
    }

    public function test_a_line_is_tied_to_its_other_half_among_the_lines_the_reader_sees(): void
    {
        $out = $this->line($this->alice, $this->courant, -30000, '2026-02-05', 'VIR VERS LIVRET');
        $in = $this->line($this->alice, $this->livret, 30000, '2026-02-07', 'VIR RECU');
        $this->line($this->alice, $this->courant, 30000, '2026-02-06', 'MEME COMPTE');               // same account: not a half
        $this->line($this->alice, $this->joint, 30000, '2026-05-01', 'TROP LOIN');                   // three months later
        $this->line($this->alice, $this->joint, 29999, '2026-02-06', 'AUTRE MONTANT');
        $hidden = $this->line($this->bob, $this->bobPrivate, 30000, '2026-02-05', 'LIGNE DE BOB');   // out of Alice's reach

        $page = $this->page($this->alice, ['ligne' => $out->id])->assertSee('Rattacher une opération à un virement')->assertSee('VIR RECU');
        $this->assertSame([$in->id], $page->viewData('candidates')->modelKeys());
        $page->assertDontSee('LIGNE DE BOB')->assertDontSee('MEME COMPTE')->assertDontSee('TROP LOIN')->assertDontSee('AUTRE MONTANT');
        // A line she cannot see cannot be tied, whatever the browser sends.
        $this->page($this->alice, ['ligne' => $out->id])->call('link', $hidden->id)->assertNotFound();
        $this->page($this->alice, ['ligne' => $hidden->id])->assertDontSee('LIGNE DE BOB')->call('single')->assertNotFound();

        $page->call('link', $in->id)->assertHasNoErrors()->assertSet('line', '');
        $this->assertSame(0, array_sum(array_map(abs(...), array_diff_key($this->flows($this->alice), ['income' => 0]))), 'Neither an expense nor funds in or out.');
        // The three lines left alone are still incomes: 300,00 + 300,00 + 299,99. The two tied ones count for nothing.
        $this->assertSame(89999, $this->flows($this->alice)['income']);
        $transfer = DB::table('transfers')->first();
        $this->assertSame([$this->alice->id, true], [$transfer->created_by, $transfer->confirmed_at !== null]);
        $this->assertEqualsCanonicalizing([$out->id, $in->id], DB::table('transactions')->where('transfer_id', $transfer->id)->pluck('id')->all());
        // Once tied, a line is no longer offered.
        $this->page($this->alice, ['ligne' => $out->id])->assertDontSee('Rattacher une opération à un virement');
    }

    public function test_a_one_line_transfer_is_declared_then_completed_or_undone(): void
    {
        $out = $this->line($this->alice, $this->courant, -30000, '2026-02-05', 'VIR VERS AUTRE BANQUE');

        // The other account is not tracked: the line alone is a transfer, and counts as funds out.
        $this->page($this->alice, ['ligne' => $out->id])->assertSee('Aucune opération de montant opposé')->call('single')->assertHasNoErrors();
        $this->assertSame(['income' => 0, 'expense' => 0, 'funds_in' => 0, 'funds_out' => -30000, 'adjustments' => 0], $this->flows($this->alice));
        $single = DB::table('transfers')->value('id');
        $this->page($this->alice)->assertSee('Virements à une seule ligne')->assertSee('VIR VERS AUTRE BANQUE')->assertDontSee('Compléter avec cette ligne');

        // Later its other half arrives (the other account is tracked now, its statement imported).
        $in = $this->line($this->alice, $this->livret, 30000, '2026-02-08', 'VIR RECU');
        $this->page($this->bob)->call('complete', $single, $in->id)->assertNotFound();
        $this->page($this->alice)->assertSee('Compléter avec cette ligne')->call('complete', $single, $in->id)->assertHasNoErrors()->assertDontSee('Virements à une seule ligne');
        $this->assertSame(0, array_sum(array_map(abs(...), $this->flows($this->alice))), 'Internal now: nothing in, nothing out.');
        $this->assertSame([1, 2], [DB::table('transfers')->whereNotNull('confirmed_at')->count(), DB::table('transactions')->whereNotNull('transfer_id')->count()]);
        // A transfer that has its two lines takes no third.
        $third = $this->line($this->alice, $this->joint, 30000, '2026-02-08', 'AUTRE');
        $this->page($this->alice)->call('complete', DB::table('transfers')->value('id'), $third->id)->assertHasErrors('transfers');

        // Undone from the register by its author, and by nobody else: both lines stay, ordinary again.
        Livewire::actingAs($this->alice)->test(Transactions::class)->call('startEditing', $out->id)->assertSet('editMode', 'transfer')->call('dissolve')->assertHasNoErrors();
        $this->assertSame([0, 3], [DB::table('transfers')->count(), DB::table('transactions')->whereNull('deleted_at')->whereNull('transfer_id')->count()]);
        $this->assertSame(['income' => 60000, 'expense' => -30000, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows($this->alice));
    }

    public function test_the_hidden_guess_of_someone_else_changes_nothing_of_what_the_reader_sees(): void
    {
        // Alice guessed that a line of the joint account is the other half of a line of her private account.
        $guessed = $this->line($this->alice, $this->joint, 80000, '2026-02-06', 'VIR RECU 800');
        $control = $this->line($this->alice, $this->joint, 45000, '2026-02-06', 'VIR RECU 450');
        Transfer::link($this->line($this->alice, $this->courant, -80000, '2026-02-05', 'Vers le joint'), $guessed, confirmed: false);
        // Bob has, in his own account, a line that could be the other half of each.
        $his800 = $this->line($this->bob, $this->bobPrivate, -80000, '2026-02-05', 'Sortie 800');
        $his450 = $this->line($this->bob, $this->bobPrivate, -45000, '2026-02-05', 'Sortie 450');

        // For Bob the two joint lines behave alike: same panel, same candidates, same register.
        foreach ([[$guessed, $his800], [$control, $his450]] as [$jointLine, $own]) {
            $panel = $this->page($this->bob, ['ligne' => $jointLine->id])->assertSee('Rattacher une opération à un virement');
            $this->assertSame([$own->id], $panel->viewData('candidates')->modelKeys());
            $this->assertSame([$jointLine->id], $this->page($this->bob, ['ligne' => $own->id])->viewData('candidates')->modelKeys());
            Livewire::actingAs($this->bob)->test(Transactions::class)->call('startEditing', $jointLine->id)->assertSet('editMode', 'line')->assertSee('La rattacher à un virement');
        }
        $this->page($this->bob)->assertSee('Aucun virement supposé')->assertDontSee('Vers le joint')->assertDontSee('Courant Alice');

        // He ties the guessed line to his own: the guess of Alice gives way, without a word (R-06).
        $this->page($this->bob, ['ligne' => $his800->id])->call('link', $guessed->id)->assertHasNoErrors();
        $this->assertSame([[$this->bob->id, true]], DB::table('transfers')->get()->map(fn (object $t) => [$t->created_by, $t->confirmed_at !== null])->all());
        $this->page($this->alice)->assertSee('Aucun virement supposé');
    }

    public function test_a_removed_transfer_is_not_restored_by_someone_who_no_longer_sees_both_lines(): void
    {
        $this->actingAs($this->alice);
        $transfer = Transfer::between($this->courant, $this->joint, 80000, CarbonImmutable::parse('2026-02-05'), 'Alimentation du compte joint');
        $transfer->remove();
        // The joint account leaves her reach (another household): she sees one line of two.
        DB::table('accounts')->where('id', $this->joint->id)->update(['household_id' => Household::factory()->create()->id, 'owner_id' => User::factory()->create()->id]);

        $this->assertThrows(fn () => Transfer::query()->findOrFail($transfer->id)->restoreRemoved(), \DomainException::class);
        $this->assertSame(2, DB::table('transactions')->whereNotNull('deleted_at')->count());
        $this->assertSame(1, DB::table('transfers')->whereNotNull('removed_at')->count());
    }

    public function test_identifiers_are_random_and_tell_neither_order_nor_time(): void
    {
        // AD-009: version 4, random. Created one after the other, they do not sort in that order
        // (twenty in a row sorted by chance: one in 20!), and none starts like the current time.
        $ids = [];
        for ($n = 0; $n < 20; $n++) {
            $ids[] = $this->line($this->alice, $this->courant, -100, '2026-02-05', 'X')->id;
        }
        $sorted = $ids;
        sort($sorted);
        $this->assertNotSame($sorted, $ids);
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        }
        $this->assertGreaterThan(15, count(array_unique(array_map(fn (string $id) => substr($id, 0, 4), $ids))), 'No common prefix made of a timestamp.');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', Account::factory()->ownedBy($this->alice)->create()->id);
    }

    public function test_only_the_author_undoes_a_transfer_from_the_register(): void
    {
        $this->actingAs($this->alice);
        Transfer::between($this->courant, $this->joint, 80000, CarbonImmutable::parse('2026-02-05'), 'Alimentation du compte joint');
        $jointLeg = DB::table('transactions')->where('account_id', $this->joint->id)->value('id');

        // Bob sees one line of it: he edits it as a locked line and has nothing to dissolve.
        Livewire::actingAs($this->bob)->test(Transactions::class)->call('startEditing', $jointLeg)->assertSet('editMode', 'locked')->call('dissolve')->assertNotFound();
        $this->page($this->bob)->call('dissolve', DB::table('transfers')->value('id'))->assertNotFound();
        $this->page($this->bob)->call('dissolve', (string) Str::uuid())->assertNotFound();
        $this->assertSame(2, DB::table('transactions')->whereNotNull('transfer_id')->count());
    }
}
