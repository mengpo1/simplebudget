<?php

namespace Tests\Feature\Exports;

use App\Models\Account;
use App\Models\Category;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The JSON file of the register (REQ-24, DF-033, docs/EXPORTS.md), byte for byte: a versioned
 * envelope, what the file was asked for, then one line of the register on each line of the file —
 * amounts in integer cents, days as YYYY-MM-DD, moments in UTC, text as it is.
 *
 * Read on 15 June 2026 at noon in Paris: 10:00 in UTC. Every expected file is written by hand.
 */
class RegisterJsonExportTest extends TestCase
{
    use ReadsExports, RefreshDatabase;

    private const OPENING = '{"format":"simplebudget-export","version":1,"scope":"transactions","exported_at":"2026-06-15T10:00:00Z",'."\n";

    private const ACCOUNT = 'acc00000-0000-4000-8000-000000000001';

    private User $zoe;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->zoe = User::factory()->create(['name' => 'Zoé Test']);
        $this->actingAs($this->zoe);
        $this->account = Account::factory()->ownedBy($this->zoe)->create(['id' => self::ACCOUNT, 'name' => 'Compte chèques']);
    }

    private function line(int $n, string $on, int $cents, string $label): Transaction
    {
        return Transaction::factory()->on($this->account)->create(['id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    private function own(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('user_id', $this->zoe->id)->where('code', $code)->sole();
    }

    public function test_the_file_is_written_byte_for_byte_as_documented(): void
    {
        $this->line(1, '2026-01-02', -1250, 'Café crème « Élan » a/b "c"')->update(['label' => '=Corrigé; à la main']);
        $marked = $this->line(2, '2026-01-08', -4210, 'Panier du samedi');
        $marked->categorise($this->own('food.groceries'));
        $marked->markFixed(true);
        $marked->forceFill(['exceptional' => true])->save();
        $this->line(3, '2026-01-09', 123456789012, 'Grosse rentrée')->categorise($this->own('food'));
        $this->line(4, '2026-01-10', 0, 'Rien du tout');
        $groceries = $this->own('food.groceries');
        $food = $this->own('food');

        $expected = self::OPENING
            .'"filters":{"sort":"date","direction":"asc"},'."\n"
            .'"transactions":['."\n"
            .'{"id":"00000000-0000-4000-8000-000000000001","booked_on":"2026-01-02","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"=Corrigé; à la main","original_label":"Café crème « Élan » a/b \"c\"","amount_cents":-1250,"currency":"EUR","category":null,'
            .'"nature":"expense","fixed_charge":false,"exceptional":false,"deleted":false},'."\n"
            .'{"id":"00000000-0000-4000-8000-000000000002","booked_on":"2026-01-08","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"Panier du samedi","original_label":"Panier du samedi","amount_cents":-4210,"currency":"EUR",'
            .'"category":{"id":"'.$groceries->id.'","name":"Courses","parent":{"id":"'.$food->id.'","name":"Alimentation"}},'
            .'"nature":"expense","fixed_charge":true,"exceptional":true,"deleted":false},'."\n"
            .'{"id":"00000000-0000-4000-8000-000000000003","booked_on":"2026-01-09","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"Grosse rentrée","original_label":"Grosse rentrée","amount_cents":123456789012,"currency":"EUR",'
            .'"category":{"id":"'.$food->id.'","name":"Alimentation","parent":null},'
            .'"nature":"expense","fixed_charge":false,"exceptional":false,"deleted":false},'."\n"
            .'{"id":"00000000-0000-4000-8000-000000000004","booked_on":"2026-01-10","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"Rien du tout","original_label":"Rien du tout","amount_cents":0,"currency":"EUR","category":null,'
            .'"nature":"nil","fixed_charge":false,"exceptional":false,"deleted":false}'."\n"
            .']'."\n"
            .'}'."\n";

        $json = $this->jsonFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']);

        $this->assertSame($expected, $json);
        // Amounts are whole numbers of cents: no decimal mark, no exponent, no quotes around them.
        $this->assertSame(4, preg_match_all('/"amount_cents":-?\d+,/', $json));
        $this->assertSame([-1250, -4210, 123456789012, 0], array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['transactions'], 'amount_cents'));
    }

    public function test_a_file_without_any_line_is_still_a_whole_file(): void
    {
        $this->assertSame(
            self::OPENING.'"filters":{"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe),
        );
    }

    /**
     * The file says which filters it was made with: those that were read and applied, as they were
     * understood — a bound in cents, a text without the spaces around it.
     */
    public function test_the_file_says_the_filters_it_was_made_with(): void
    {
        $food = $this->own('food');

        $json = $this->jsonFile($this->zoe, [
            'compte' => self::ACCOUNT, 'du' => '2026-01-01', 'au' => '2026-12-31', 'min' => '10', 'max' => '1 000,50', 'type' => 'expense',
            'categorie' => $food->id, 'fixe' => '1', 'exceptionnelle' => '1', 'futur' => '1', 'repartition' => 'none', 'libelle' => 'PANIER DU SAMEDI',
            'q' => '  panier ', 'tri' => 'amount', 'sens' => 'asc',
        ]);

        $this->assertSame(
            self::OPENING
            .'"filters":{"account":["acc00000-0000-4000-8000-000000000001"],"from":"2026-01-01","to":"2026-12-31","min_cents":1000,"max_cents":100050,'
            .'"category":"'.$food->id.'","fixed":true,"exceptional":true,"future":true,"sharing":"none","label":"PANIER DU SAMEDI","type":"expense",'
            .'"search":"panier","sort":"amount","direction":"asc"},'."\n"
            .'"transactions":['."\n".']'."\n".'}'."\n",
            $json,
        );
    }

    /**
     * A filter that cannot be read is no filter, or matches nothing, as on the page — and the file
     * never repeats a value it did not understand.
     */
    public function test_a_filter_that_cannot_be_read_is_never_repeated(): void
    {
        $this->line(1, '2026-01-02', -1250, 'Seule ligne');
        $one = '{"id":"00000000-0000-4000-8000-000000000001","booked_on":"2026-01-02","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"Seule ligne","original_label":"Seule ligne","amount_cents":-1250,"currency":"EUR","category":null,"nature":"expense","fixed_charge":false,"exceptional":false,"deleted":false}';

        // Left out, as on the page: a day that does not exist, a bound that is no amount, a type, a sort and a direction nobody knows.
        $this->assertSame(
            self::OPENING.'"filters":{"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".$one."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe, ['du' => '2026-02-30', 'au' => '<script>', 'min' => 'abc', 'max' => '1e3', 'type' => 'everything', 'tri' => 'id; drop table', 'sens' => 'sideways',
                'fixe' => 'yes', 'exceptionnelle' => '2', 'futur' => 'true', 'libelle' => ['x'], 'q' => ['y']]),
        );
        // Left out as well: bytes that are no text at all, which the database would refuse to read.
        $this->assertSame(
            self::OPENING.'"filters":{"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".$one."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe, ['q' => "\xC3\x28", 'libelle' => "\xFF\xFE", 'compte' => "\xC3", 'tri' => "\xA0"]),
        );
        $this->assertSame([], $this->csvIds($this->csvFile($this->zoe, ['ids' => "\xC3\x28,\xFF"])));
        // Matching nothing, as on the page: an account, a category or a split that is no identifier or no choice.
        $this->assertSame(
            self::OPENING.'"filters":{"account":[],"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe, ['compte' => "' or 1=1 --"]),
        );
        $this->assertSame(
            self::OPENING.'"filters":{"category":null,"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe, ['categorie' => 'toutes']),
        );
        $this->assertSame(
            self::OPENING.'"filters":{"sharing":null,"sort":"date","direction":"desc"},'."\n".'"transactions":['."\n".']'."\n".'}'."\n",
            $this->jsonFile($this->zoe, ['repartition' => 'everything']),
        );
    }

    /**
     * Ticked lines: the file says so, and how many lines it holds — never how many identifiers came.
     */
    public function test_a_file_of_ticked_lines_says_how_many_lines_it_holds(): void
    {
        $this->line(1, '2026-01-02', -1250, 'Première');
        $this->line(2, '2026-01-03', -2000, 'Deuxième');
        $this->line(3, '2026-01-04', -3000, 'Troisième');
        $row = fn (int $n, string $on, string $label, int $cents) => '{"id":"00000000-0000-4000-8000-00000000000'.$n.'","booked_on":"'.$on.'","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},'
            .'"label":"'.$label.'","original_label":"'.$label.'","amount_cents":'.$cents.',"currency":"EUR","category":null,"nature":"expense","fixed_charge":false,"exceptional":false,"deleted":false}';

        $json = $this->jsonFile($this->zoe, [
            'ids' => '00000000-0000-4000-8000-000000000003,00000000-0000-4000-8000-000000000001,00000000-0000-4000-8000-000000000001,pas-un-identifiant,99999999-9999-4999-8999-999999999999',
            'tri' => 'date', 'sens' => 'asc',
            // The filters of the page do not narrow what was ticked: like every action on ticked lines.
            'type' => 'income', 'q' => 'rien de tel',
        ]);

        $this->assertSame(
            self::OPENING.'"filters":{"selection":true,"count":2,"sort":"date","direction":"asc"},'."\n"
            .'"transactions":['."\n".$row(1, '2026-01-02', 'Première', -1250).",\n".$row(3, '2026-01-04', 'Troisième', -3000)."\n".']'."\n".'}'."\n",
            $json,
        );
    }
}
