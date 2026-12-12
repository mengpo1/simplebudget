<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
                'categoryPicked', 'changed', 'bulkCategory',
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

    /** The field of the category of the only group the queue lists, as its page names it for the browser. */
    private function groupField(): string
    {
        $html = (string) $this->actingAs($this->member)->get('/transactions/a-categoriser')->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/wire:model\.live="(picked\.[^"]+)"/', $html, $found), 'One group in the queue.');

        return $found[1][0];
    }

    /**
     * Everything a choice of a category may write, as it stands: every line, and how many versions there are.
     *
     * @return array<int, mixed>
     */
    private function written(): array
    {
        return [DB::table('transactions')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(), DB::table('transaction_versions')->count()];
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

    /**
     * The same request written by hand, byte by byte, with these bytes for value of one property — valid UTF-8 or
     * not: what no test client can write, since it encodes what it sends, and what a raw request can.
     */
    private function replayBytes(string $state, string $property, string $bytes): TestResponse
    {
        $body = json_encode(['components' => [['snapshot' => $state, 'updates' => [$property => 'BYTES-GO-HERE'], 'calls' => []]]], JSON_THROW_ON_ERROR);
        $this->assertSame(1, substr_count($body, 'BYTES-GO-HERE'), 'One place for the bytes.');

        return $this->call('POST', app(HandleRequests::class)->getUpdateUri(), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_LIVEWIRE' => '1',
        ], str_replace('BYTES-GO-HERE', $bytes, $body));
    }

    /** @param  list<string>  $texts */
    #[DataProvider('screens')]
    public function test_a_text_of_a_screen_sent_as_another_kind_of_value_is_never_an_error(string $page, array $texts): void
    {
        $state = $this->stateOf($page);
        $before = $this->written();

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

        $this->assertSame($before, $this->written(), 'A forged request writes no line and no version.');
        $this->assertSame([], $this->logged->getRecords(), 'A forged request writes nothing to the technical log.');
    }

    public function test_a_list_or_a_switch_left_without_a_value_is_not_found(): void
    {
        $register = $this->stateOf('/transactions');
        $categories = $this->stateOf('/categories');
        $queue = $this->stateOf('/transactions/a-categoriser');

        // Nothing, or an empty text where a list is expected: both would leave the property without a value.
        foreach ([null, ''] as $value) {
            foreach (['entry', 'edit', 'shares', 'selected', 'categorySearch'] as $list) {
                $this->replay($register, [$list => $value])->assertNotFound();
            }
            $this->replay($categories, ['entry' => $value])->assertNotFound();
            $this->replay($queue, ['picked' => $value])->assertNotFound();
        }
        $this->replay($categories, ['showArchived' => null])->assertNotFound();

        $this->assertSame([], $this->logged->getRecords());
    }

    public function test_a_choice_of_a_category_or_a_counter_sent_as_another_kind_of_value_is_never_an_error(): void
    {
        $register = $this->stateOf('/transactions');
        $queue = $this->stateOf('/transactions/a-categoriser');
        $group = $this->groupField();
        $search = 'categorySearch.'.DB::table('transactions')->sole()->id;
        $before = $this->written();

        // The categories chosen for the groups of the queue, and what is typed to find the category of each line of
        // the register, are lists: a text, a number or a switch is turned away by the framework ("page expired").
        foreach (['x', 12, true] as $value) {
            $this->replay($queue, ['picked' => $value])->assertStatus(419);
            $this->replay($register, ['categorySearch' => $value])->assertStatus(419);
        }
        // A list of anything names no group and no line of the page.
        foreach ([['x'], [['x']], ['x' => ['y' => 12]]] as $list) {
            $this->replay($queue, ['picked' => $list])->assertOk();
            $this->replay($register, ['categorySearch' => $list])->assertOk();
        }
        // For one group or one line, whatever is no text reads as no category chosen and nothing typed; a text that
        // names no category chooses none.
        foreach ([null, 12, true, ['x'], 'x', '11111111-1111-4111-8111-111111111111'] as $value) {
            $this->replay($queue, [$group => $value])->assertOk();
            $this->replay($register, [$search => $value])->assertOk();
        }

        // The notice of the queue is a text that may be empty: a list is none; a number or a switch reads as a text.
        $this->replay($queue, ['notice' => ['x']])->assertStatus(419);
        foreach ([12, true] as $value) {
            $this->replay($queue, ['notice' => $value])->assertOk();
        }

        // How many lines the last choice changed, on both pages: a number that always holds a value. Nothing — an
        // empty text is nothing, for a number — is not found; a text or a list is no number; a switch reads as one.
        foreach ([$register, $queue] as $state) {
            foreach ([null, ''] as $value) {
                $this->replay($state, ['changedCount' => $value])->assertNotFound();
            }
            foreach (['x', ['x']] as $value) {
                $this->replay($state, ['changedCount' => $value])->assertStatus(419);
            }
            foreach ([12, true] as $value) {
                $this->replay($state, ['changedCount' => $value])->assertOk();
            }
        }

        $this->assertSame($before, $this->written(), 'A forged request writes no line and no version.');
        $this->assertSame([], $this->logged->getRecords(), 'A forged request writes nothing to the technical log.');
    }

    public function test_a_byte_that_is_no_text_typed_for_a_category_is_not_found_and_writes_nothing(): void
    {
        $register = $this->stateOf('/transactions');
        $queue = $this->stateOf('/transactions/a-categoriser');
        $search = 'categorySearch.'.DB::table('transactions')->sole()->id;
        $group = $this->groupField();
        $before = $this->written();

        foreach ([[$register, $search], [$queue, $group]] as [$state, $property]) {
            // Written by hand with a text, the request is the one the page sends: it is accepted.
            $this->replayBytes($state, $property, 'alim')->assertOk();
            // The byte 0xFF is no UTF-8 text, alone or among letters: a body that holds it is no JSON, the framework
            // reads no screen in it and answers "not found" before any state is restored.
            foreach (["\xff", "al\xffim"] as $bytes) {
                $this->replayBytes($state, $property, $bytes)->assertNotFound();
            }
        }

        $this->assertSame($before, $this->written(), 'A forged request writes no line and no version.');
        $this->assertSame([], $this->logged->getRecords(), 'A forged request writes nothing to the technical log.');
    }

    public function test_what_a_page_told_its_reader_is_kept_by_the_server_and_never_written_by_the_browser(): void
    {
        $register = $this->stateOf('/transactions');
        $queue = $this->stateOf('/transactions/a-categoriser');
        $told = ['line' => ['for' => 'x', 'does' => [1, [0, 0, 0]]]];

        // What a page told of a choice or of an entry, before it is validated, is what the server showed: whatever
        // the browser sends for it is turned away ("page expired") — a value of the right kind as any other.
        foreach ([null, '', 'x', 12, true, [], $told] as $value) {
            foreach (['told', 'announced', 'announcedFor', 'warned'] as $kept) {
                $this->replay($register, [$kept => $value])->assertStatus(419);
            }
            $this->replay($queue, ['told' => $value])->assertStatus(419);
        }
        // One place of it, as well.
        $this->replay($register, ['told.line' => $told['line']])->assertStatus(419);
        $this->replay($queue, ['told.group:x' => $told['line']])->assertStatus(419);
        // These states are those of the pages: sent back with a notice closed and nothing else, they are accepted.
        $this->replay($register, ['notice' => ''])->assertOk();
        $this->replay($queue, ['notice' => ''])->assertOk();

        $this->assertSame([], $this->logged->getRecords());
    }

    public function test_a_forged_choice_of_a_category_classifies_nothing(): void
    {
        $register = $this->stateOf('/transactions');
        $queue = $this->stateOf('/transactions/a-categoriser');
        $group = $this->groupField();
        $line = DB::table('transactions')->sole();
        $before = $this->written();

        // The button of a group, as the page sends it — the label key of the group and the way its money goes —,
        // with a category that is none: nothing is chosen, and the page says so.
        $classify = [['method' => 'classify', 'params' => [$line->label_key, $line->amount_cents <=> 0], 'path' => '']];
        foreach ([null, '', 12, true, ['x'], 'x', '11111111-1111-4111-8111-111111111111'] as $value) {
            $answer = $this->replay($queue, [$group => $value], $classify)->assertOk();
            $this->assertStringContainsString(e('Choisissez la catégorie à donner à ces opérations.'), (string) $answer->json('components.0.effects.html'));
        }
        // The button of the ticked lines, with a category that is none: not found; a list is no text.
        $bulk = [['method' => 'categoriseSelected', 'params' => [], 'path' => '']];
        foreach ([12, true, 'x', '11111111-1111-4111-8111-111111111111'] as $value) {
            $this->replay($register, ['selected' => [$line->id], 'bulkCategory' => $value], $bulk)->assertNotFound();
        }
        $this->replay($register, ['selected' => [$line->id], 'bulkCategory' => ['x']], $bulk)->assertStatus(419);

        $this->assertSame($before, $this->written(), 'A forged choice writes no line and no version.');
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

        // The category of a line searched by what is typed for it; a category chosen for the ticked lines, or the
        // choice given back to the rules. Nothing is validated: nothing is written.
        $line = DB::table('transactions')->sole()->id;
        $groceries = DB::table('categories')->where('code', 'food.groceries')->sole()->id;
        $before = $this->written();
        $this->replay($register, ['categorySearch.'.$line => 'alim'])->assertOk();
        foreach ([$groceries, 'rules', ''] as $chosen) {
            $this->replay($register, ['selected' => [$line], 'bulkCategory' => $chosen])->assertOk();
        }
        // The queue: its notice closed, a category chosen for a group — the page tells what the choice would do —, then none.
        $queue = $this->stateOf('/transactions/a-categoriser');
        $group = $this->groupField();
        foreach ([null, ''] as $closed) {
            $this->replay($queue, ['notice' => $closed])->assertOk();
        }
        $answer = $this->replay($queue, [$group => $groceries])->assertOk();
        $this->assertStringContainsString(e('1 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.'), (string) $answer->json('components.0.effects.html'));
        $this->replay($queue, [$group => ''])->assertOk();
        $this->assertSame($before, $this->written());

        $this->assertSame([], $this->logged->getRecords());
    }
}
