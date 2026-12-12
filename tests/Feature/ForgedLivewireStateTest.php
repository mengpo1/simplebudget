<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * REQ-27 (security audit C-06): a signed-in member who replays a request of a screen with a forged state gets
 * "not found" or "page expired", never an error 500, and writes nothing to the technical log.
 *
 * The requests are real ones, sent to the address Livewire posts to with the genuine state of the page and
 * its checksum — the test helpers of Livewire would not go through that checksum — and as in production,
 * where errors are not shown. The screens and properties are those the audit found answering 500.
 */
class ForgedLivewireStateTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private TestHandler $logged;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);

        $household = Household::factory()->create();
        $this->member = User::factory()->inHousehold($household)->create();
        User::factory()->inHousehold($household)->create();
        $account = Account::factory()->ownedBy($this->member)->create();
        Account::factory()->ownedBy($this->member)->joint()->create();
        Transaction::factory()->on($account)->create(['label' => 'Ligne synthétique']);

        $this->logged = new TestHandler;
        Log::swap(new Logger('test', [$this->logged]));
    }

    /** @return array<string, array{string, list<string>}> the screen and its texts that always hold a value */
    public static function screens(): array
    {
        return [
            'dashboard' => ['/', ['period', 'accounts']],
            'transactions' => ['/transactions', [
                'account', 'from', 'to', 'min', 'max', 'type', 'category', 'fixed', 'exceptional', 'future', 'sharing', 'label', 'search', 'sort', 'direction', 'entering',
            ]],
            'transfers' => ['/virements', ['line']],
            'analyses' => ['/analyses', ['unit', 'studied', 'reference', 'equal', 'accounts']],
            'recurrences' => ['/charges', ['view', 'from']],
            'alerts' => ['/alertes', ['state']],
        ];
    }

    /** The state the page hands to the browser, as the browser would send it back. */
    private function stateOf(string $page): string
    {
        $html = (string) $this->actingAs($this->member)->get($page)->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found), 'One screen on the page.');

        return html_entity_decode($found[1][0], ENT_QUOTES);
    }

    /**
     * @param  array<string, mixed>  $updates
     * @param  list<array<string, mixed>>  $calls
     */
    private function replay(string $state, array $updates, array $calls = []): TestResponse
    {
        return $this->postJson(app(HandleRequests::class)->getUpdateUri(), [
            'components' => [['snapshot' => $state, 'updates' => (object) $updates, 'calls' => $calls]],
        ], ['X-Livewire' => '1']);
    }

    /** @param  list<string>  $texts */
    #[DataProvider('screens')]
    public function test_a_text_of_a_screen_sent_as_another_kind_of_value_is_never_an_error(string $page, array $texts): void
    {
        $state = $this->stateOf($page);

        foreach ($texts as $property) {
            // Nothing at all: the screen cannot do without this value.
            $this->replay($state, [$property => null])->assertNotFound();
            // A list: the framework turns it away by itself ("page expired").
            $this->replay($state, [$property => ['x']])->assertStatus(419);
            // A number or a switch is read as a text that names nothing; an empty text is what the page sends.
            foreach ([12, true, ''] as $value) {
                $this->replay($state, [$property => $value])->assertOk();
            }
        }

        $this->assertSame([], $this->logged->getRecords(), 'A forged request writes nothing to the technical log.');
    }

    public function test_a_list_or_a_switch_left_without_a_value_is_not_found(): void
    {
        $register = $this->stateOf('/transactions');
        $categories = $this->stateOf('/categories');

        // Nothing, or an empty text where a list is expected: both would leave the property without a value.
        foreach ([null, ''] as $value) {
            foreach (['entry', 'edit', 'shares', 'selected'] as $list) {
                $this->replay($register, [$list => $value])->assertNotFound();
            }
            $this->replay($categories, ['entry' => $value])->assertNotFound();
        }
        $this->replay($categories, ['showArchived' => null])->assertNotFound();

        $this->assertSame([], $this->logged->getRecords());
    }

    public function test_what_a_page_really_sends_is_still_accepted(): void
    {
        $register = $this->stateOf('/transactions');

        // A property that may be empty is emptied by the page itself ($set('editingId', null), a notice closed).
        foreach (['editingId', 'categorisingId', 'splittingId', 'notice'] as $property) {
            $this->replay($register, [$property => null])->assertOk();
        }
        $this->replay($this->stateOf('/alertes'), ['notice' => null])->assertOk();
        // A switch unticked, a line ticked, a field of a form emptied, a search typed.
        $this->replay($this->stateOf('/categories'), ['showArchived' => false])->assertOk();
        $this->replay($register, ['selected' => ['11111111-1111-4111-8111-111111111111']])->assertOk();
        $this->replay($register, ['entry.label' => ''])->assertOk();
        $answer = $this->replay($register, ['search' => 'synth'])->assertOk();
        $this->assertStringContainsString('Ligne synthétique', (string) $answer->json('components.0.effects.html'));
        $this->assertStringNotContainsString('Ligne synthétique', (string) $this->replay($register, ['search' => 'nothing like it'])->assertOk()->json('components.0.effects.html'));

        $this->assertSame([], $this->logged->getRecords());
    }
}
