<?php

namespace Tests\Feature\Households;

use App\Livewire\Accounts;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * AD-024 (A2): the holder of a joint account hands its responsibility over to another active member
 * of the same household — the one exception to "the holder of an account never changes" (AD-010).
 * Nothing else of the account changes, and whoever names an account or a person they may not name
 * is answered that it cannot be found.
 */
class JointAccountHandoverTest extends HouseholdCase
{
    private function page(User $user): Testable
    {
        return Livewire::actingAs($user->refresh())->test(Accounts::class);
    }

    /** What the database holds of an account. */
    private function account(string $id): array
    {
        return $this->rows('accounts', fn ($account) => $account->where('id', $id))[0];
    }

    public function test_the_holder_hands_a_joint_account_over_and_nothing_else_of_it_changes(): void
    {
        // 1 000,00 at the start of the year, 25,00 spent by Bob; and a loan repaid from this account.
        $this->line($this->bob, $this->joint, '2026-03-02', -2500, 'CARTE MARCHE DU CENTRE');
        $this->signIn($this->alice);
        Loan::open($this->joint, [
            'name' => 'Prêt auto', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0,
            'first_due_on' => '2026-02-05', 'followed_from' => null,
        ]);
        $this->assertSame(97500, $this->joint->balanceOn($this->day('2026-06-15')));
        $account = $this->account($this->joint->id);
        $rest = fn (): array => [
            $this->rows('accounts', fn ($other) => $other->where('id', '!=', $this->joint->id)), $this->rows('transactions'), $this->rows('transaction_versions'),
            $this->rows('loans'), $this->rows('loan_instalments'), $this->rows('categories'), $this->rows('users'),
        ];
        $before = $rest();
        $this->assertSame(12, DB::table('loan_instalments')->count());

        $this->travel(5)->minutes();
        // The page says what changes and what does not, offers the other active members, and asks for a confirmation.
        $page = $this->page($this->alice)->assertSee('Transmettre')
            ->call('startHandingOver', $this->joint->id)
            ->assertSee('Transmettre « Compte commun »')->assertSee('Ce qui change')->assertSee('Ce qui ne change pas')
            ->assertSee('Bob Martin (bob)')->assertSee('Chloé Martin (chloe)')
            ->assertDontSee('Alice Martin (alice)')->assertDontSee('Carol Durand')->assertDontSee('Dana Admin')
            ->call('handOver')->assertHasErrors(['handover.to', 'handover.confirmed'])
            ->set('handover.to', (string) $this->bob->id)->call('handOver')->assertHasErrors('handover.confirmed')
            ->assertSee('Cochez la case pour confirmer la transmission.');
        $this->assertSame($account, $this->account($this->joint->id));
        $this->assertSame(0, DB::table('admin_actions')->count());

        $page->set('handover.confirmed', true)->call('handOver')->assertHasNoErrors()
            ->assertSee('Compte « Compte commun » transmis à Bob Martin : cette personne en est désormais titulaire.')
            ->assertSee('Joint (titulaire : Bob Martin)')->assertDontSee('Ce qui change');

        // The holder, and nothing else: the same joint account of the same household, with its lines, its balance and its loan.
        $this->assertSame(array_merge($account, ['owner_id' => $this->bob->id]), $this->account($this->joint->id));
        $this->assertSame($before, $rest());
        $this->assertSame(97500, $this->joint->refresh()->balanceOn($this->day('2026-06-15')));

        // One line of the journal, in the name of who gave; who received is told on their home page, and nobody else.
        $this->assertSame(
            [['actor_id' => $this->alice->id, 'subject_id' => $this->bob->id, 'action' => 'joint_account_received', 'details' => 'compte « Compte commun »', 'created_at' => '2026-06-15 12:05:00']],
            array_map(fn (array $entry) => array_diff_key($entry, ['id' => true, 'first_shown_at' => true]), $this->rows('admin_actions')),
        );
        $this->actingAs($this->bob->refresh())->get('/')->assertOk()
            ->assertSee('15/06/2026 12:05 — Responsabilité d’un compte joint reçue : compte « Compte commun »')
            ->assertSee('— par Alice Martin (alice), précédent titulaire');
        $this->get('/profil/securite')->assertOk()->assertSee('Responsabilité d’un compte joint reçue')->assertSee('Alice Martin (alice), précédent titulaire');
        foreach ([$this->alice, $this->chloe] as $other) {
            $this->actingAs($other->refresh())->get('/')->assertOk()->assertDontSee('compte joint reçue');
            $this->get('/profil/securite')->assertOk()->assertDontSee('compte joint reçue');
        }
    }

    public function test_who_received_it_manages_it_and_who_gave_it_no_longer_does(): void
    {
        $this->page($this->alice)->set('handingOverId', $this->joint->id)->set('handover.to', (string) $this->bob->id)->set('handover.confirmed', true)
            ->call('handOver')->assertHasNoErrors();

        // Alice sees and uses the account like any member, and manages it no more.
        $this->page($this->alice)->assertSee('Compte commun')->assertSee('Joint (titulaire : Bob Martin)')->assertDontSee('Transmettre');
        foreach ([['startEditing', $this->joint->id], ['archive', $this->joint->id], ['unarchive', $this->joint->id], ['startHandingOver', $this->joint->id]] as $call) {
            $this->page($this->alice)->call(...$call)->assertForbidden();
        }
        $this->page($this->alice)->set('handingOverId', $this->joint->id)->set('handover.to', (string) $this->chloe->id)->set('handover.confirmed', true)->call('handOver')->assertForbidden();
        $this->line($this->alice, $this->joint, '2026-06-10', -1500, 'CARTE BOULANGERIE');
        $this->assertSame($this->bob->id, DB::table('accounts')->where('id', $this->joint->id)->value('owner_id'));

        // Bob renames it, archives it — and hands it over, archived as it is, to Chloé.
        $this->page($this->bob)->assertSee('Transmettre')->call('startEditing', $this->joint->id)->set('edit.name', 'Compte du foyer')->call('update')->assertHasNoErrors();
        $this->page($this->bob)->call('archive', $this->joint->id)->assertHasNoErrors();
        $this->page($this->bob)->set('showArchived', true)->assertSee('Transmettre')
            ->call('startHandingOver', $this->joint->id)->assertSee('Transmettre « Compte du foyer »')
            ->set('handover.to', (string) $this->chloe->id)->set('handover.confirmed', true)->call('handOver')->assertHasNoErrors();
        $account = $this->account($this->joint->id);
        $this->assertSame([$this->chloe->id, $this->martin->id, 'Compte du foyer'], [$account['owner_id'], $account['household_id'], $account['name']]);
        $this->assertNotNull($account['archived_at']);
        $this->page($this->chloe)->call('unarchive', $this->joint->id)->assertHasNoErrors();
        $this->assertSame(
            [[$this->alice->id, $this->bob->id, 'compte « Compte commun »'], [$this->bob->id, $this->chloe->id, 'compte « Compte du foyer »']],
            DB::table('admin_actions')->orderBy('id')->get()->map(fn (object $entry) => [$entry->actor_id, $entry->subject_id, $entry->details])->all(),
        );
    }

    public function test_the_household_of_a_person_changes_once_they_hold_no_joint_account(): void
    {
        // Alice holds the joint account: her household is not changed, and the refusal says nothing of why.
        $this->move($this->alice, null)->assertHasErrors(['users' => 'Le foyer de alice ne peut pas être modifié pour le moment.']);
        $this->assertSame($this->martin->id, $this->alice->household_id);

        $this->page($this->alice)->set('handingOverId', $this->joint->id)->set('handover.to', (string) $this->bob->id)->set('handover.confirmed', true)
            ->call('handOver')->assertHasNoErrors();

        // She holds none any more and leaves; Bob, who now holds it, stays.
        $this->move($this->alice, null)->assertHasNoErrors();
        $this->assertNull($this->alice->household_id);
        $this->move($this->bob, $this->durand)->assertHasErrors(['users' => 'Le foyer de bob ne peut pas être modifié pour le moment.']);
        $this->assertSame($this->martin->id, $this->bob->household_id);
        // No joint account is ever held outside its household.
        $this->assertSame(0, DB::table('accounts')->join('users', 'users.id', '=', 'accounts.owner_id')->whereNotNull('accounts.household_id')
            ->where(fn ($held) => $held->whereNull('users.household_id')->orWhereColumn('users.household_id', '!=', 'accounts.household_id'))->count());

        // The only member of a household can neither hand its joint account over nor leave: a limit, said on the page.
        $this->page($this->carol)->call('startHandingOver', $this->durandJoint->id)
            ->assertSee('Aucun autre membre actif dans votre foyer : ce compte ne peut pas être transmis pour le moment.')->assertDontSee('Nouveau titulaire');
        $this->move($this->carol, null)->assertHasErrors('users');
    }

    public function test_an_account_or_a_person_that_may_not_be_named_cannot_be_found(): void
    {
        $gone = User::factory()->inHousehold($this->martin)->disabled()->create(['name' => 'Denis Martin', 'username' => 'denis']);
        $unknown = (string) Str::uuid();
        $accounts = $this->rows('accounts');

        // The form offers neither a member whose access is closed, nor anybody of another household.
        $this->page($this->alice)->call('startHandingOver', $this->joint->id)->assertSee('Bob Martin (bob)')->assertDontSee('Denis Martin')->assertDontSee('Carol Durand');

        // Nobody but its holder: a member is refused as for any other change; anybody else finds nothing.
        $handOver = fn (User $by, string $account, int|string $to): Testable => $this->page($by)
            ->set('handingOverId', $account)->set('handover.to', (string) $to)->set('handover.confirmed', true)->call('handOver');
        $this->page($this->bob)->assertDontSee('Transmettre')->call('startHandingOver', $this->joint->id)->assertForbidden();
        $handOver($this->bob, $this->joint->id, $this->bob->id)->assertForbidden();
        foreach ([$this->carol, $this->admin] as $stranger) {
            $this->page($stranger)->call('startHandingOver', $this->joint->id)->assertNotFound();
            $handOver($stranger, $this->joint->id, $stranger->id)->assertNotFound();
        }
        // No private account, not even one's own; no identifier made up.
        foreach ([$this->aliceCourant->id, $this->bobCourant->id, $this->durandJoint->id, $unknown, 'not-an-identifier', '1'] as $account) {
            $this->page($this->alice)->call('startHandingOver', $account)->assertNotFound();
            $handOver($this->alice, $account, $this->bob->id)->assertNotFound();
        }
        // Nobody but another active member of the household: not oneself, not a member whose access is closed, not
        // a person of another household or of none, not a person who does not exist — one same answer for all.
        foreach ([$this->alice->id, $gone->id, $this->carol->id, $this->admin->id, 999999, '-1', 'bob', '1 or 1=1'] as $to) {
            $handOver($this->alice, $this->joint->id, $to)->assertNotFound();
        }

        // The rule itself answers alike, whatever the page checked before it.
        $refused = function (User $by, callable $write): string {
            $this->signIn($by);
            try {
                $write();
            } catch (DomainException $refusal) {
                return $refusal->getMessage();
            }
            $this->fail('A handover the rules refuse was accepted.');
        };
        $answers = [];
        foreach ([$this->alice->id, $gone->id, $this->carol->id, $this->admin->id, 999999] as $to) {
            $answers[] = $refused($this->alice, fn () => $this->joint->refresh()->handOverTo($to));
        }
        $answers[] = $refused($this->alice, fn () => $this->aliceCourant->refresh()->handOverTo($this->bob->id));
        $answers[] = $refused($this->bob, fn () => $this->joint->refresh()->handOverTo($this->chloe->id));
        $answers[] = $refused($this->carol, fn () => $this->joint->refresh()->handOverTo($this->carol->id));
        $this->assertSame(['Ce compte ou cette personne est introuvable.'], array_values(array_unique($answers)));
        $this->assertCount(8, $answers);

        $this->assertSame($accounts, $this->rows('accounts'));
        $this->assertSame(0, DB::table('admin_actions')->count());
    }

    public function test_a_handover_changes_neither_what_is_private_nor_what_is_joint(): void
    {
        // The guard of the model still holds for everything else: neither holder nor sharing changes through a save.
        foreach (['owner_id' => $this->bob->id, 'household_id' => null] as $column => $value) {
            $this->signIn($this->alice);
            $this->assertSame('Le titulaire et le partage d’un compte ne changent pas après sa création.', $this->refusal(fn () => $this->joint->refresh()->forceFill([$column => $value])->save()));
        }
        $this->signIn($this->alice);
        $this->joint->refresh()->handOverTo($this->bob->id);

        $this->assertSame([$this->bob->id, $this->martin->id], [$this->joint->owner_id, $this->joint->household_id]);
        $this->assertSame('Bob Martin', $this->joint->owner?->name);
        // What Bob holds for himself is as it was, and Alice gained nothing on it.
        $this->assertSame([$this->bob->id, null], array_values((array) DB::table('accounts')->where('id', $this->bobCourant->id)->first(['owner_id', 'household_id'])));
        $this->signIn($this->alice);
        $this->assertSame(0, Transaction::query()->where('account_id', $this->bobCourant->id)->count());
    }
}
