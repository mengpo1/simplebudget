<?php

namespace Tests\Feature\Exports;

use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Who may ask for an export, and how (REQ-24, DF-033): a signed-in person whose account is usable,
 * by a form that carries its token — never by an address —, as a download nobody keeps along the way.
 * A refusal says nothing of the data: its whole answer is searched for what the file would have held.
 */
class ExportAccessTest extends TestCase
{
    use ReadsExports, RefreshDatabase;

    /** What a file of this person would hold: looked for in every refusal. */
    private const SECRETS = ['Ligne de Zoé', 'Compte chèques de Zoé', '-42,42', '-4242'];

    private User $zoe;

    private Transaction $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->zoe = User::factory()->create(['name' => 'Zoé Test']);
        // As an installation runs: the page of an error is the plain one, not the one a developer reads.
        config(['app.debug' => false]);
        $this->actingAs($this->zoe);
        $account = Account::factory()->ownedBy($this->zoe)->create(['name' => 'Compte chèques de Zoé']);
        $this->line = Transaction::factory()->on($account)->create(['booked_on' => '2026-03-02', 'amount_cents' => -4242, 'label' => 'Ligne de Zoé']);
        $this->app['auth']->forgetGuards();
    }

    private function assertSaysNothing(string $answer): void
    {
        foreach ([...self::SECRETS, $this->line->id] as $secret) {
            $this->assertStringNotContainsString($secret, $answer);
        }
    }

    public function test_nobody_reads_an_export_without_signing_in(): void
    {
        $answers = [
            $this->get(route('exports')),
            $this->post(route('exports.transactions'), ['format' => 'csv']),
            $this->post(route('exports.transactions'), ['format' => 'json', 'ids' => $this->line->id]),
            $this->post(route('exports.data')),
        ];

        foreach ($answers as $answer) {
            $answer->assertRedirect(route('login'));
            $this->assertSaysNothing((string) $answer->getContent());
        }
        $this->assertGuest();
    }

    public function test_an_export_is_asked_by_a_form_never_by_an_address(): void
    {
        $this->actingAs($this->zoe);

        foreach ([route('exports.transactions', ['format' => 'csv']), route('exports.transactions', ['format' => 'json']), route('exports.data')] as $address) {
            $answer = $this->get($address)->assertStatus(405);
            $this->assertSaysNothing((string) $answer->getContent());
        }
    }

    /**
     * The tests of this project send their forms without a token, which the framework lets through
     * while it runs tests. Here it is told it runs for real: a form without its token is refused,
     * the same form with it is answered.
     */
    public function test_an_export_is_refused_without_the_token_of_its_form(): void
    {
        $this->app['env'] = 'production';
        $this->actingAs($this->zoe);

        foreach ([[route('exports.transactions'), ['format' => 'csv']], [route('exports.transactions'), ['format' => 'json']], [route('exports.data'), []]] as [$address, $form]) {
            $refused = $this->post($address, $form)->assertStatus(419);
            $this->assertSaysNothing((string) $refused->getContent());
            $wrong = $this->withSession(['_token' => 'jeton-de-test'])->post($address, ['_token' => 'un-autre-jeton'] + $form)->assertStatus(419);
            $this->assertSaysNothing((string) $wrong->getContent());

            $file = $this->withSession(['_token' => 'jeton-de-test'])->post($address, ['_token' => 'jeton-de-test'] + $form)->assertOk()->streamedContent();
            $this->assertStringContainsString('Ligne de Zoé', $file);
        }
    }

    public function test_a_disabled_account_reads_nothing(): void
    {
        $this->zoe->forceFill(['disabled_at' => now()])->save();

        foreach ([[route('exports.transactions'), ['format' => 'csv']], [route('exports.data'), []]] as [$address, $form]) {
            // Signed out and sent to the sign-in page, like on every page.
            $answer = $this->actingAs($this->zoe->refresh())->post($address, $form)->assertRedirect(route('login'));
            $this->assertSaysNothing((string) $answer->getContent());
            $this->assertGuest();
        }
        $this->actingAs($this->zoe->refresh())->get('/')->assertRedirect(route('login'));
    }

    public function test_a_password_to_change_comes_before_any_export(): void
    {
        $this->zoe->forceFill(['password_change_required' => true])->save();
        $this->actingAs($this->zoe->refresh());

        // Sent to the page where a password is chosen, like on every page.
        $this->get('/')->assertRedirect(route('profile.security'));
        $this->get(route('exports'))->assertRedirect(route('profile.security'));
        foreach ([[route('exports.transactions'), ['format' => 'csv']], [route('exports.transactions'), ['format' => 'json']], [route('exports.data'), []]] as [$address, $form]) {
            $answer = $this->post($address, $form)->assertRedirect(route('profile.security'));
            $this->assertSaysNothing((string) $answer->getContent());
        }
    }

    public function test_a_format_nobody_knows_is_refused_without_a_file(): void
    {
        $this->actingAs($this->zoe);

        foreach ([['format' => 'xlsx'], ['format' => 'CSV '], ['format' => ['csv']], ['format' => ''], [], ['format' => 'csv', 'ids' => [$this->line->id]]] as $form) {
            $answer = $this->from(route('transactions'))->post(route('exports.transactions'), $form)->assertRedirect(route('transactions'));
            $answer->assertSessionHasErrorsIn('export', array_key_exists('ids', $form) ? 'ids' : 'format');
            $this->assertSaysNothing((string) $answer->getContent());
        }
    }

    /**
     * More identifiers than a person ticks by hand: refused with a sentence, shown on the register.
     */
    public function test_too_many_ticked_lines_are_refused_with_a_sentence(): void
    {
        $this->actingAs($this->zoe);
        // 10 811 identifiers of 36 characters and their commas: 400 006 characters, six more than the form takes.
        $ids = implode(',', array_fill(0, 10811, $this->line->id));
        $this->assertSame(400006, strlen($ids));

        $answer = $this->from(route('transactions'))->post(route('exports.transactions'), ['format' => 'csv', 'ids' => $ids])->assertRedirect(route('transactions'));

        $this->assertSaysNothing((string) $answer->getContent());
        // The register it sends back to says why, as the next page a browser asks for.
        $this->get(route('transactions'))->assertOk()->assertSee('Trop d’opérations cochées pour un seul fichier : exportez plutôt les opérations filtrées.');
        // Said once: the page asked again no longer says it.
        $this->get(route('transactions'))->assertOk()->assertDontSee('Trop d’opérations cochées');
        $this->from(route('transactions'))->post(route('exports.transactions'), ['format' => 'json', 'ids' => $ids])
            ->assertSessionHasErrorsIn('export', ['ids' => 'Trop d’opérations cochées pour un seul fichier : exportez plutôt les opérations filtrées.']);
        // One identifier less, and the form is taken: 399 969 characters.
        $this->assertSame([$this->line->id], $this->csvIds($this->csvFile($this->zoe, ['ids' => substr($ids, 0, -37)])));
    }

    /**
     * A download, named after what it is and the day, that no cache keeps and no browser guesses the type of.
     */
    public function test_a_file_is_a_download_nobody_keeps(): void
    {
        $expected = [
            [route('exports.transactions'), ['format' => 'csv'], 'text/csv; charset=UTF-8', 'attachment; filename=simplebudget-operations-2026-06-15.csv'],
            [route('exports.transactions'), ['format' => 'json'], 'application/json', 'attachment; filename=simplebudget-operations-2026-06-15.json'],
            [route('exports.data'), [], 'application/json', 'attachment; filename=simplebudget-donnees-2026-06-15.json'],
        ];

        foreach ($expected as [$address, $form, $type, $disposition]) {
            $answer = $this->actingAs($this->zoe)->post($address, $form)->assertOk();

            $answer->assertHeader('Content-Type', $type);
            $answer->assertHeader('Content-Disposition', $disposition);
            $answer->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame('no-store, private', $answer->headers->get('Cache-Control'));
            $this->assertStringContainsString('Ligne de Zoé', $answer->streamedContent());
        }
    }

    public function test_the_register_offers_the_export_of_its_lines(): void
    {
        $page = Livewire::actingAs($this->zoe)->withQueryParams(['type' => 'expense', 'q' => 'ligne', 'tri' => 'amount'])->test(Transactions::class);

        $page->assertSeeHtml('action="'.route('exports.transactions').'"')
            ->assertSee('Exporter toutes les opérations filtrées (1)')
            // The filters of the page go with the form, under the names they have in its address.
            ->assertSeeHtml('<input type="hidden" name="type" value="expense">')
            ->assertSeeHtml('<input type="hidden" name="q" value="ligne">')
            ->assertSeeHtml('<input type="hidden" name="tri" value="amount">')
            ->assertSeeHtml('<input type="hidden" name="sens" value="desc">')
            ->assertSeeHtml('<input type="hidden" name="compte" value="">')
            ->assertSeeHtml('name="format" value="csv"')
            ->assertSeeHtml('name="format" value="json"')
            // Nothing is ticked yet: the export of the ticked lines comes with the bar of the selection.
            ->assertDontSee('Exporter les opérations cochées')->assertDontSeeHtml('name="ids"');
        $this->assertSame(1, substr_count($page->html(), 'name="_token"'));

        // A line is ticked: the bar offers the export of the ticked lines, which the page writes in one field.
        $page->set('selected', [$this->line->id])
            ->assertSee('Exporter les opérations cochées')
            ->assertSeeHtml('<input type="hidden" name="ids" value="'.$this->line->id.'">')
            ->assertSeeHtml('<input type="hidden" name="q" value="ligne">');
        // Each of the two forms carries the token of the session, and offers both formats.
        $this->assertSame(2, substr_count($page->html(), 'name="_token"'));
        $this->assertSame(2, substr_count($page->html(), 'name="format" value="csv"'));
        $this->assertSame(2, substr_count($page->html(), 'name="format" value="json"'));
    }

    public function test_the_page_of_the_exports_offers_the_whole_file(): void
    {
        $this->actingAs($this->zoe);

        $this->get(route('exports'))->assertOk()
            ->assertSee('Télécharger toutes mes données financières (JSON)')
            ->assertSee('action="'.route('exports.data').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('Un export n\'est pas une sauvegarde', false);
        // Reached from every page.
        $this->get('/')->assertOk()->assertSee('href="'.route('exports').'"', false);
    }
}
