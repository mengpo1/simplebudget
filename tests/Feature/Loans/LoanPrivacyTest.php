<?php

namespace Tests\Feature\Loans;

use App\Livewire\Dashboard;
use App\Loans\Overview;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;

/**
 * Who reads what of a loan (DF-016, AD-022, INV-18): a loan belongs to the account its instalments
 * are paid from. On a private account it is its owner's alone — the other member of the household,
 * another household and the administrator see no name, no amount, no count, no identifier and no
 * state of it, on no page, and reach it by no action whatever identifier is sent. On a joint
 * account the members of the household read it and decide about it, each in their name.
 */
class LoanPrivacyTest extends LoanCase
{
    private Loan $private;

    private Loan $shared;

    private Transaction $paid;

    /**
     * Alice's own loan — 25 000,00 at 2,35 %, its first instalment paid —, and the loan of the
     * household on the joint account, the one of LoanCase.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileUploadConfiguration::disk());
        $this->private = $this->loan(null, ['name' => 'Prêt personnel secret', 'lender' => 'Crédit Discret', 'principal_cents' => 2500000, 'rate_milli_percent' => 2350, 'instalments' => 48, 'insurance_cents' => 777]);
        $this->paid = $this->line($this->courant, '2026-02-05', -$this->instalment($this->private, 1)->total(), 'PRLV CREDIT DISCRET');
        $this->private->match($this->instalment($this->private, 1), $this->paid);
        $this->shared = $this->loan($this->joint, ['name' => 'Prêt commun']);
    }

    /** Everything the database holds of loans: to see that nobody else's act wrote anything. */
    private function stored(): string
    {
        return DB::table('loans')->orderBy('id')->get()->toJson().DB::table('loan_instalments')->orderBy('id')->get()->toJson();
    }

    public function test_a_loan_on_a_private_account_is_its_owners_alone(): void
    {
        $stored = $this->stored();
        $first = $this->instalment($this->private, 1);
        $second = $this->instalment($this->private, 2);
        // What would give it away: its names, its figures as a page prints them, its identifiers.
        // 25 000,00 at 2,35 % over 48 months: 546,21 a month — 553,98 with the insurance —, and 24 502,75 left once the first is paid.
        $secrets = ['Prêt personnel secret', 'Crédit Discret', 'PRLV CREDIT DISCRET', 'Courant Alice', $this->euros('25 000,00'), $this->euros('24 502,75'),
            $this->euros('546,21'), $this->euros('553,98'), $this->euros('7,77'), '2,35 %', $this->private->id, $first->id, $this->paid->id];
        $mine = fn (): string => DB::table('transactions')->whereIn('account_id', [$this->courant->id, $this->joint->id])->orderBy('id')->get()->toJson();
        $lines = $mine();
        // Alice's page holds each of them — but the identifier of the line, which no page prints.
        $shown = $this->page($this->alice, ['detail' => $this->private->id]);
        foreach (array_slice($secrets, 0, -1) as $secret) {
            $shown->assertSee($secret);
        }

        $inHousehold = User::factory()->admin()->inHousehold($this->household)->create(['name' => 'Eve Admin']);
        foreach ([$this->bob, $this->carol, $this->admin, $inHousehold] as $other) {
            $this->actingAs($other);
            $own = match (true) {
                $other->is($this->bob) => $this->line($this->bobCourant, '2026-03-05', -10000),
                $other->is($this->carol) => $this->line($this->carolCourant, '2026-03-05', -10000),
                default => null,
            };
            // Nothing is read: neither the loan, nor an instalment, nor its figures, nor what is left to repay.
            $this->assertSame([null, null, 0, 0], [Loan::query()->find($this->private->id), LoanInstalment::query()->find($first->id), LoanInstalment::query()->where('loan_id', $this->private->id)->count(), Loan::query()->where('account_id', $this->courant->id)->count()]);
            $this->assertNull(Transaction::query()->find($this->paid->id));
            $seesJoint = $other->household_id === $this->household->id;
            // On the home page: what is left of the joint loan for a member of the household — by the payments, none
            // of which is set: its five instalments due wait —, nothing for anybody else. And nothing of what Alice's own
            // loan rests on: its instalment paid, whose split is an estimate, is counted for her alone.
            $this->assertSame(
                $seesJoint
                    ? ['cents' => 1000000, 'count' => 1, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 1], 'estimated' => 0, 'incomplete' => 1, 'incoherent' => 0]
                    : ['cents' => 0, 'count' => 0, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 0],
                Overview::outstanding(null, CarbonImmutable::today()),
            );

            // The page, opened on its identifier or not, and the home page: not a word, a figure or an identifier of it.
            foreach ([$this->page($other), $this->page($other, ['detail' => $this->private->id]), Livewire::actingAs($other)->test(Dashboard::class), Livewire::actingAs($other)->withQueryParams(['comptes' => $this->courant->id])->test(Dashboard::class)] as $page) {
                foreach ($secrets as $secret) {
                    $page->assertDontSee($secret);
                }
            }
            $this->actingAs($other)->get('/credits?detail='.$this->private->id)->assertOk()->assertDontSee('secret')->assertDontSee('Discret');
            $this->page($other, ['detail' => $this->private->id])->assertDontSee('chiffres et échéancier')->call('open', $this->private->id)->assertDontSee('chiffres et échéancier');
            if (! $seesJoint) {
                Livewire::actingAs($other)->test(Dashboard::class)->assertDontSee('1 crédit(s)');
                $this->page($other)->assertSee($other->is($this->carol) ? 'Aucun crédit n\'est suivi sur les comptes que vous voyez.' : 'Aucun compte à suivre.', false);
            }

            // Every action, with the identifiers of the loan, of its instalments and of its payment: not found.
            $forged = [
                ['startEditing', [$this->private->id]], ['recalculate', [$this->private->id]], ['recalculate', [$this->private->id, $second->id]],
                ['startCorrecting', [$second->id]], ['choose', [$second->id]], ['unmatch', [$first->id]], ['match', [$second->id, $this->paid->id]],
                ['repayEarly', [$this->private->id]], ['end', [$this->private->id]], ['reopen', [$this->private->id]],
            ];
            if ($own !== null) {
                // A line of their own for an instalment that is none of theirs; an instalment of theirs — if they have one — for a line that is not.
                $forged[] = ['match', [$second->id, $own->id]];
            }
            if ($seesJoint) {
                $forged[] = ['match', [$this->instalment($this->shared, 1)->id, $this->paid->id]];
                $forged[] = ['recalculate', [$this->shared->id, $second->id]];
            }
            foreach ($forged as [$action, $arguments]) {
                $this->page($other)->call($action, ...$arguments)->assertNotFound();
            }
            // Forged state, as a browser may send it: the loan or the instalment said to be the one worked on.
            $this->page($other)->set('editing', $this->private->id)->set('form.name', 'Pris')->call('save')->assertNotFound();
            $this->page($other)->set('correctingId', $second->id)->set('part.due_on', '2026-03-05')->call('correct')->assertNotFound();
            $this->page($other)->set('openId', $this->private->id)->set('early.on', '2026-06-20')->set('early.principal', '10')->call('repayEarly', $this->private->id)->assertNotFound();
            $this->page($other)->set('openId', $this->private->id)->set('file', UploadedFile::fake()->createWithContent('e.csv', "Date;Capital;Interets\n05/02/2026;1,00;0,00\n"))->assertNotFound();
            $this->page($other)->set('openId', $this->private->id)->set('step', 'preview')->call('preview')->assertNotFound();
            $this->page($other)->set('openId', $this->private->id)->set('step', 'preview')->call('confirmImport')->assertNotFound();
            // A loan cannot be entered on an account that is not theirs: the same answer as for no account.
            $this->page($other)->call('startCreating')->set(['form.account' => $this->courant->id, 'form.name' => 'Pris', 'form.principal' => '1000', 'form.rate' => '1', 'form.instalments' => '12', 'form.started_on' => '2026-01-05', 'form.first_due_on' => '2026-02-05'])
                ->call('save')->assertHasErrors('form.account')->assertDontSee('Courant Alice');

            // And the rules themselves answer "not found", whoever calls them.
            $this->actingAs($other);
            foreach ([
                fn () => $this->private->amend($this->terms(['name' => 'Pris'])),
                fn () => $this->private->recalculate(),
                fn () => $this->private->correct($second, CarbonImmutable::parse('2026-03-05'), 1, 1, 1, 1),
                fn () => $this->private->repayEarly(CarbonImmutable::parse('2026-06-20'), 1000, 0),
                fn () => $this->private->replaceSchedule([['due_on' => '2026-02-05', 'principal' => 2500000, 'interest' => 0, 'insurance' => 0, 'fees' => 0, 'balance' => 0]]),
                fn () => $this->private->unmatch($first),
                fn () => $this->private->end(CarbonImmutable::today()),
                fn () => Loan::open($this->courant, $this->terms()),
            ] as $write) {
                $this->assertSame(Loan::NOT_FOUND, $this->refusal($write));
            }
            if ($own !== null) {
                $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->private->match($second, $own)));
            }
            $this->assertSame([], Overview::of($this->private, CarbonImmutable::today(), proposals: true)['rows']);
        }
        $this->assertSame([], FileUploadConfiguration::storage()->allFiles());

        // Nothing was changed by any of them, and Alice reads her loan as she left it.
        $this->assertSame([$stored, 2], [$this->stored(), DB::table('loans')->count()]);
        $this->assertSame($lines, $mine());
        $this->actingAs($this->alice);
        // 25 000,00 − 497,25 of principal paid by the first instalment.
        $this->assertSame(['paid', 2450275, 2], [$this->states($this->private)[1], $this->figures($this->private)['outstanding']['cents'], Loan::query()->count()]);
        // She alone reads what that figure rests on: with the joint loan, 24 502,75 + 10 000,00 left, both by the payments;
        // one value is an estimate — her instalment paid, its split worked out here —, and both loans have instalments
        // due without a payment.
        $this->assertSame(['cents' => 3450275, 'count' => 2, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 2], 'estimated' => 1, 'incomplete' => 2, 'incoherent' => 0], Overview::outstanding(null, CarbonImmutable::today()));

        // A visitor is sent to the sign-in page; without anybody signed in, nothing is read and nothing is written.
        $this->app['auth']->forgetGuards();
        $this->get('/credits')->assertRedirect('/login');
        $this->assertSame([0, 0, ['cents' => 0, 'count' => 0, 'origins' => ['observed' => 0, 'updated' => 0, 'payments' => 0], 'estimated' => 0, 'incomplete' => 0, 'incoherent' => 0]], [Loan::query()->count(), LoanInstalment::query()->count(), Overview::outstanding(null, CarbonImmutable::today())]);
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => $this->private->end(CarbonImmutable::today())));
        $this->assertSame(Loan::NOT_FOUND, $this->refusal(fn () => Loan::open($this->courant, $this->terms())));
        $this->assertSame($stored, $this->stored());
    }

    public function test_a_loan_on_a_joint_account_is_read_and_decided_by_the_members_in_their_name(): void
    {
        $taken = $this->line($this->joint, '2026-02-05', -85607);
        $own = $this->line($this->courant, '2026-03-05', -85607);

        // Bob reads the joint loan — its schedule, its figures — and nothing of Alice's own.
        $this->actingAs($this->bob);
        $this->assertSame(['Prêt commun'], Loan::query()->pluck('name')->all());
        $this->assertSame(12, LoanInstalment::query()->count());
        $page = $this->page($this->bob, ['detail' => $this->shared->id])
            ->assertSeeInOrder(['Vos crédits', 'Prêt commun', 'Compte commun', $this->euros('10 000,00'), 'Prêt commun — chiffres et échéancier', 'Proposé :', '05/02/2026 — '.self::DEBIT])
            ->assertSee('crédit créé, par Alice Martin')->assertDontSee('Prêt personnel secret')->assertDontSee('Courant Alice');
        // He sets the payment of the joint account against the first instalment, corrects the second, ends the loan: each in his name.
        $page->call('match', $this->instalment($this->shared, 1)->id, $taken->id)->assertHasNoErrors()->assertSee('rapprochée d’un paiement du 05/02/2026, par Bob Martin');
        $this->shared->correct($this->instalment($this->shared, 2), CarbonImmutable::parse('2026-03-05'), 81780, 3827, 100, 0);
        // A line of Alice's own account is none he sees: not found; and one he sees on his own account pays nothing here.
        $page->call('match', $this->instalment($this->shared, 3)->id, $own->id)->assertNotFound();
        $his = $this->line($this->bobCourant, '2026-04-05', -85607);
        $this->page($this->bob, ['detail' => $this->shared->id])->call('match', $this->instalment($this->shared, 3)->id, $his->id)
            ->assertHasErrors('loans')->assertSee('Le paiement d’une échéance est une opération du compte de prélèvement du crédit.');
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('9 185,60'), 'sur 1 crédit(s)']);

        // Alice reads what Bob decided, with his name and the payment he set; her own loan is added to what she owes.
        $this->actingAs($this->alice);
        $first = $this->instalment($this->shared, 1);
        $this->assertSame([$taken->id, $this->bob->id, 'paid', 'manual'], [$first->transaction_id, $first->matched_by, $this->states($this->shared)[1], $this->instalment($this->shared, 2)->source]);
        $this->page($this->alice, ['detail' => $this->shared->id])
            ->assertSeeInOrder(['crédit créé, par Alice Martin', 'échéance n° 1 rapprochée d’un paiement du 05/02/2026, par Bob Martin', 'échéance n° 2 corrigée, par Bob Martin'])
            ->assertSeeInOrder(['corrigée à la main', 'non rapprochée']);
        // 25 000,00 − 497,25 on her own loan, and 9 185,60 on the joint one: 33 688,35.
        Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSeeInOrder(['Capital restant dû', $this->euros('33 688,35'), 'sur 2 crédit(s)']);
        // Her own line pays her own loan, never the joint one: the payment of an instalment is a line of its account.
        $this->assertStringContainsString('compte de prélèvement', $this->refusal(fn () => $this->shared->match($this->instalment($this->shared, 3), $own)));
        $this->shared->end(CarbonImmutable::today());
        $this->actingAs($this->bob);
        $this->assertSame('crédit terminé — Alice Martin', collect($this->history($this->shared))->last());

        // Another household and the administrator see nothing of the joint loan either.
        foreach ([$this->carol, $this->admin] as $other) {
            $this->page($other, ['detail' => $this->shared->id])->assertDontSee('Prêt commun')->assertDontSee('Compte commun')->assertDontSee($this->shared->id)
                ->call('reopen', $this->shared->id)->assertNotFound();
            $this->page($other)->call('unmatch', $first->id)->assertNotFound();
            $this->actingAs($other);
            $this->assertSame([0, 0], [Loan::query()->count(), LoanInstalment::query()->count()]);
        }
        $this->assertSame([$taken->id, '2026-06-15'], [$this->instalment($this->shared, 1)->transaction_id, DB::table('loans')->where('id', $this->shared->id)->value('ended_on')]);
    }
}
