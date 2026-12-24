<?php

namespace Tests\Feature\Categories;

use App\Enums\CategoryKind;
use App\Livewire\Uncategorised;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The lines to categorise, label by label (DESIGN.md §4.2; docs/FINANCE.md R-17, R-18; AD-034): what a group
 * holds, what classifying it does — told first, then done —, what is put forward, and what nobody else learns
 * from any of it. The figures expected are worked out by hand from the lines written here. Synthetic data only.
 */
class UncategorisedQueueTest extends TestCase
{
    use RefreshDatabase;

    private const NBSP = "\u{A0}";

    private Household $household;

    private User $alice;

    private User $bob;

    /** Of another household. */
    private User $carol;

    private Account $courant;

    private Account $joint;

    private Account $bobs;

    private Account $carols;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobs = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
        $this->carols = Account::factory()->ownedBy($this->carol)->opening(0, '2026-01-01')->create(['name' => 'Courant Carol']);
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    private function privateCategory(User $owner, string $name): Category
    {
        $category = new Category(['name' => $name]);
        $category->user_id = $owner->id;
        $category->kind = CategoryKind::Expense;
        $category->save();

        return $category;
    }

    /** A line recorded by a person who sees its account. */
    private function line(User $by, Account $account, string $label, int $cents, string $on = '2026-02-03'): Transaction
    {
        $this->actingAs($by);

        return Transaction::factory()->on($account)->create(['label' => $label, 'amount_cents' => $cents, 'booked_on' => $on]);
    }

    /** A category chosen by hand for a line, as the register does it. */
    private function chosen(User $by, Transaction $line, Category $category): void
    {
        $this->actingAs($by);
        $line->categorise($category);
    }

    private function queue(User $reader): Testable
    {
        return Livewire::actingAs($reader)->test(Uncategorised::class);
    }

    /** The name the page gives a group: its direction and its label key, digested — written here as the page documents it. */
    private static function group(string $key, int $direction): string
    {
        return 'g'.substr(hash('sha256', $direction.'|'.$key), 0, 20);
    }

    /**
     * @return array{0: ?string, 1: ?string} the code — or the name — of the category of the line as stored, and its source
     */
    private function stored(Transaction $line): array
    {
        $row = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.id', $line->id)->first(['categories.code', 'categories.name', 'transactions.category_source']);

        return [$row->code ?? $row->name, $row->category_source];
    }

    /**
     * The lines of the first test: one label going out on two accounts, coming in, and of a nil amount; another
     * label on the joint account, one of its lines dated after today — recorded on a day the clock of the server
     * was ahead —; a line that has a category; the same label on the private account of another member and in
     * another household.
     *
     * @return array<string, Transaction>
     */
    private function household(): array
    {
        $lines = [
            'out1' => $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -1000, '2026-02-03'),
            'out2' => $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -2550, '2026-02-10'),
            'out3' => $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -1, '2026-02-05'),
            'joint' => $this->line($this->alice, $this->joint, 'ZED BOUTIQUE', -400, '2026-02-07'),
            'in' => $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', 700, '2026-02-04'),
            'nil' => $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', 0, '2026-02-06'),
            'quartz1' => $this->line($this->alice, $this->joint, 'ATELIER QUARTZ', -1234, '2026-03-01'),
            'quartz2' => $this->line($this->alice, $this->joint, 'ATELIER QUARTZ', -4321, '2026-03-02'),
            'classified' => $this->line($this->alice, $this->courant, 'KIOSQUE VERT', -500, '2026-02-08'),
            'bobs' => $this->line($this->bob, $this->bobs, 'ZED BOUTIQUE', -7777, '2026-02-08'),
            'carols' => $this->line($this->carol, $this->carols, 'ZED BOUTIQUE', -3333, '2026-02-09'),
        ];
        $this->chosen($this->alice, $lines['classified'], $this->common('food.groceries'));
        $this->travelTo(CarbonImmutable::parse('2026-09-01 12:00'));
        $lines['later'] = $this->line($this->alice, $this->joint, 'ATELIER QUARTZ', -9999, '2026-08-20');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        return $lines;
    }

    public function test_a_group_is_a_label_and_a_direction_with_the_count_and_the_sum_of_the_lines_its_reader_sees(): void
    {
        $this->household();

        // Alice: out, 1000 + 2550 + 1 on her account and 400 on the joint one = 3951 cents in 4 lines, from the 3rd to
        // the 10th; the other label, 1234 + 4321 = 5555 in 2 lines, the line dated after today not being counted yet; the nil
        // amount and the money in, each alone, the nil one first. 4 + 2 + 1 + 1 = 8 lines in 4 groups.
        $this->queue($this->alice)
            ->assertSee('8 opérations sans catégorie · 4 groupes par libellé')
            ->assertSeeInOrder([
                'ZED BOUTIQUE', 'Sorties', '4 opérations · -39,51'.self::NBSP.'€', 'du 03/02/2026 au 10/02/2026', 'Compte joint, Courant Alice',
                'ATELIER QUARTZ', 'Sorties', '2 opérations · -55,55'.self::NBSP.'€', 'du 01/03/2026 au 02/03/2026', 'Compte joint',
                'ZED BOUTIQUE', 'Montant nul', '1 opération · 0,00'.self::NBSP.'€', 'le 06/02/2026', 'Courant Alice',
                'ZED BOUTIQUE', 'Entrées', '1 opération · 7,00'.self::NBSP.'€', 'le 04/02/2026', 'Courant Alice',
            ])
            ->assertSee('Classer les 4 opérations')
            ->assertSee('Classer les 2 opérations')
            ->assertSee('Classer l\'opération')
            // Neither the line that has a category, nor anything of the private account of another member.
            ->assertDontSee('KIOSQUE VERT')
            ->assertDontSee('Courant Bob')
            ->assertDontSee('-81,77')
            ->assertDontSee('Courant Carol');

        // Bob: the line of the joint account and his own, 400 + 7777 = 8177 cents in 2 lines; nothing of what Alice
        // holds alone — not her lines, not their sum, not her account.
        $this->queue($this->bob)
            ->assertSee('4 opérations sans catégorie · 2 groupes par libellé')
            ->assertSeeInOrder([
                'ATELIER QUARTZ', '2 opérations · -55,55'.self::NBSP.'€', 'Compte joint',
                'ZED BOUTIQUE', 'Sorties', '2 opérations · -81,77'.self::NBSP.'€', 'du 07/02/2026 au 08/02/2026', 'Compte joint, Courant Bob',
            ])
            ->assertDontSee('-39,51')
            ->assertDontSee('Courant Alice')
            ->assertDontSee('Montant nul')
            ->assertDontSee('Entrées');

        // Another household: its own line, and nothing of this one.
        $this->queue($this->carol)
            ->assertSee('1 opération sans catégorie · 1 groupe par libellé')
            ->assertSee('1 opération · -33,33'.self::NBSP.'€')
            ->assertSee('Courant Carol')
            ->assertDontSee('Compte joint')
            ->assertDontSee('ATELIER QUARTZ');
    }

    public function test_classifying_a_group_makes_each_of_its_lines_a_choice_made_by_hand_once_told(): void
    {
        $lines = $this->household();
        $out = self::group('ZED BOUTIQUE', -1);
        $page = $this->queue($this->alice);

        // Nothing chosen: nothing is done.
        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasErrors(["group.{$out}"])->assertSee('Choisissez la catégorie à donner à ces opérations.');
        $this->assertSame([null, null], $this->stored($lines['out1']));

        // The category is chosen: what the button will do is told, and nothing is written.
        $page->set("picked.{$out}", $this->common('food.groceries')->id)
            ->assertSee('4 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.');
        $this->assertSame([null, null], $this->stored($lines['out1']));

        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasNoErrors()
            ->assertSet('notice', '4 opération(s) classée(s) en « Alimentation › Courses ».')
            ->assertSee('Voir les 4 opération(s) modifiée(s)')
            // 8 lines less the 4 classified; the group is gone.
            ->assertSee('4 opérations sans catégorie · 3 groupes par libellé')
            ->assertDontSee('Classer les 4 opérations');

        // Each line of the group is a choice made by hand — none merely follows the others.
        foreach (['out1', 'out2', 'out3', 'joint'] as $one) {
            $this->assertSame(['food.groceries', 'manual'], $this->stored($lines[$one]), $one);
        }
        // Money in and a nil amount of the same label learn nothing from it; nor does anything the reader does not see.
        foreach (['in', 'nil', 'quartz1', 'later', 'bobs', 'carols'] as $one) {
            $this->assertSame([null, null], $this->stored($lines[$one]), $one);
        }
        // The lines the register lists as changed are these four.
        $changed = session('register.changed');
        sort($changed);
        $expected = [$lines['out1']->id, $lines['out2']->id, $lines['out3']->id, $lines['joint']->id];
        sort($expected);
        $this->assertSame($expected, $changed);
    }

    public function test_a_line_a_category_cannot_be_given_to_is_left_and_said_to_be(): void
    {
        $lines = $this->household();
        $secret = $this->privateCategory($this->alice, 'Projet secret');
        $out = self::group('ZED BOUTIQUE', -1);

        // A private category goes to the lines of the private account only (R-17): 3 of the 4.
        $page = $this->queue($this->alice)->set("picked.{$out}", $secret->id)
            ->assertSee('3 opération(s) seront classée(s) en « Projet secret ». Aucune autre opération ne changera. 1 opération(s) du groupe laissée(s) telle(s) quelle(s) : cette catégorie n’y est pas utilisable.')
            ->assertSee('Classer les 3 opérations');

        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasNoErrors()
            ->assertSet('notice', '3 opération(s) classée(s) en « Projet secret ». 1 opération(s) du groupe laissée(s) telle(s) quelle(s) : cette catégorie n’y est pas utilisable.')
            // What is left of the group: the line of the joint account, 400 cents.
            ->assertSee('1 opération · -4,00'.self::NBSP.'€');
        foreach (['out1', 'out2', 'out3'] as $one) {
            $this->assertSame(['Projet secret', 'manual'], $this->stored($lines[$one]), $one);
        }
        $this->assertSame([null, null], $this->stored($lines['joint']));

        // A group that is on a joint account only cannot take it at all: it is not among its choices, and a request
        // that names it all the same writes nothing.
        $quartz = self::group('ATELIER QUARTZ', -1);
        $page->set("picked.{$quartz}", $secret->id)
            ->assertSee('Aucune opération de ce groupe ne peut prendre cette catégorie.')
            ->call('classify', 'ATELIER QUARTZ', -1)->assertHasErrors(["group.{$quartz}"]);
        $this->assertSame([null, null], $this->stored($lines['quartz1']));
    }

    public function test_the_three_things_a_choice_does_to_the_other_lines_are_told_apart_then_done(): void
    {
        $courses = $this->common('food.groceries');
        // The dictionary knows this label: a first line of the joint account gets « Courses » from it.
        $fromDictionary = $this->line($this->bob, $this->joint, 'CARREFOUR MARKET', -1100);
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored($fromDictionary));
        // While that category is archived, the dictionary gives nothing: two lines arrive without a category, and
        // one more recorded on a day the clock of the server was ahead. The category is then put back in service.
        $courses->forceFill(['archived_at' => now()])->save();
        $jointOne = $this->line($this->bob, $this->joint, 'CARREFOUR MARKET', -400);
        $jointTwo = $this->line($this->bob, $this->joint, 'CARREFOUR MARKET', -600);
        $this->travelTo(CarbonImmutable::parse('2026-09-01 12:00'));
        $later = $this->line($this->bob, $this->joint, 'CARREFOUR MARKET', -900, '2026-08-20');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        $courses->forceFill(['archived_at' => null])->save();
        // On her own account Alice chose « Restaurants » for a line of that label; another line of hers learnt it.
        $mine = $this->line($this->alice, $this->courant, 'CARREFOUR MARKET', -1000);
        $this->chosen($this->alice, $mine, $this->common('food.restaurants'));
        $learnt = $this->line($this->alice, $this->courant, 'CARREFOUR MARKET', -2000);
        $this->assertSame(['food.restaurants', 'learned'], $this->stored($learnt));
        $this->assertSame([[null, null], [null, null], [null, null]], [$this->stored($jointOne), $this->stored($jointTwo), $this->stored($later)]);
        $out = self::group('CARREFOUR MARKET', -1);

        // The group: the two lines of the joint account that count today, 400 + 600 = 1000 cents. Classified in
        // « Courses »: the line dated after today takes the category; the line of Alice that had learnt « Restaurants »
        // now reads two different choices and is left without a category; the line that held « Courses » from the
        // dictionary keeps it, from this choice. One of each, told apart — never added up.
        $told = '1 autre(s) opération(s) de même libellé prendront cette catégorie.'
            .' 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.'
            .' 1 autre(s) opération(s) de même libellé garderont leur catégorie : seule la provenance de leur classement changera.';
        $page = $this->queue($this->alice)->assertSee('2 opérations · -10,00'.self::NBSP.'€')
            // Her choice on her own account is put forward; she takes another category.
            ->assertSet("picked.{$out}", $this->common('food.restaurants')->id)
            ->set("picked.{$out}", $courses->id)
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Courses ». '.$told);
        $this->assertSame([[null, null], [null, null], [null, null]], [$this->stored($jointOne), $this->stored($jointTwo), $this->stored($later)]);
        $this->assertSame(['food.restaurants', 'learned'], $this->stored($learnt));
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored($fromDictionary));

        $page->call('classify', 'CARREFOUR MARKET', -1)->assertHasNoErrors()
            ->assertSet('notice', '2 opération(s) classée(s) en « Alimentation › Courses ».'
                .' 1 autre(s) opération(s) de même libellé ont pris cette catégorie.'
                .' 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.'
                .' 1 autre(s) opération(s) de même libellé ont gardé leur catégorie : seule la provenance de leur classement a changé.')
            // 2 chosen and 3 others: the five lines the register lists as changed.
            ->assertSee('Voir les 5 opération(s) modifiée(s)');
        $this->assertSame(['food.groceries', 'manual'], $this->stored($jointOne));
        $this->assertSame(['food.groceries', 'manual'], $this->stored($jointTwo));
        $this->assertSame(['food.groceries', 'learned'], $this->stored($later));
        $this->assertSame([null, null], $this->stored($learnt));
        $this->assertSame(['food.groceries', 'learned'], $this->stored($fromDictionary));
        // The choice Alice made by hand before is hers still.
        $this->assertSame(['food.restaurants', 'manual'], $this->stored($mine));
    }

    public function test_a_category_is_put_forward_only_to_the_person_who_chose_it_on_a_private_account_and_never_applied_alone(): void
    {
        $mine = $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -1000);
        $this->chosen($this->alice, $mine, $this->common('food.groceries'));
        $jointOne = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -400);
        $jointTwo = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -600);
        $refund = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', 500);
        $out = self::group('ZED BOUTIQUE', -1);
        $in = self::group('ZED BOUTIQUE', 1);
        $courses = $this->common('food.groceries');

        // Alice: her choice is put forward for the lines going out of the joint account, with where it comes from and
        // what validating it would do. Nothing for the money in: a choice made for money out teaches it nothing.
        $page = $this->queue($this->alice)
            ->assertSet("picked.{$out}", $courses->id)
            ->assertSet('picked', [$out => $courses->id])
            ->assertSee('Proposition : vous avez déjà choisi cette catégorie pour ce libellé sur l\'un de vos comptes privés. Rien n\'est classé tant que vous ne validez pas.', false)
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.');
        // Shown, and nothing more: no line is written by a proposal.
        $this->assertSame([null, null], $this->stored($jointOne));
        $this->assertSame([null, null], $this->stored($jointTwo));
        $this->assertSame([], DB::table('transaction_versions')->whereIn('transaction_id', [$jointOne->id, $jointTwo->id])->where('action', '!=', 'created')->pluck('id')->all());

        // Bob sees the same two lines and nothing of a choice Alice made on an account of hers.
        $this->queue($this->bob)
            ->assertSee('2 opérations · -10,00'.self::NBSP.'€')
            ->assertSet('picked', [])
            ->assertDontSee('Proposition')
            ->assertDontSee('seront classée(s)');

        // Set aside, a proposal is not made again on this page.
        $this->actingAs($this->alice);
        $page->set("picked.{$out}", '')->assertSet("picked.{$out}", '')->assertDontSee('Proposition')->assertDontSee('seront classée(s)');
        $page->set("picked.{$in}", '')->assertSet("picked.{$out}", '');

        // Taken up by the button of the group — and by it only.
        $this->queue($this->alice)->call('classify', 'ZED BOUTIQUE', -1)->assertHasNoErrors()
            ->assertSet('notice', '2 opération(s) classée(s) en « Alimentation › Courses ».');
        $this->assertSame(['food.groceries', 'manual'], $this->stored($jointOne));
        $this->assertSame(['food.groceries', 'manual'], $this->stored($jointTwo));
        $this->assertSame([null, null], $this->stored($refund));
    }

    public function test_a_private_category_or_a_choice_of_another_person_is_never_put_forward(): void
    {
        // Alice chose a private category of hers; Bob chose a common one on his own account.
        $secret = $this->privateCategory($this->alice, 'Projet secret');
        $this->chosen($this->alice, $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -1000), $secret);
        $this->chosen($this->bob, $this->line($this->bob, $this->bobs, 'ATELIER QUARTZ', -1500), $this->common('food.restaurants'));
        $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -400);
        $this->line($this->bob, $this->joint, 'ATELIER QUARTZ', -600);
        $zed = self::group('ZED BOUTIQUE', -1);
        $quartz = self::group('ATELIER QUARTZ', -1);

        // Alice: her private category cannot go to a joint account — not put forward —, and what Bob chose on his
        // account is unknown to her.
        $this->queue($this->alice)->assertSet('picked', [])->assertDontSee('Proposition')->assertDontSee('Projet secret');
        // Bob: his own choice, for the label he made it for, and nothing of Alice's.
        $this->queue($this->bob)->assertSet('picked', [$quartz => $this->common('food.restaurants')->id])
            ->assertSee('Proposition')->assertDontSee('Projet secret')->assertSet("picked.{$zed}", null);
    }

    public function test_a_category_learnt_from_a_choice_made_on_the_joint_account_is_not_put_forward_as_a_choice_of_the_reader(): void
    {
        // Bob classifies a line of the joint account by hand, removes it, records another line of the label there —
        // no choice teaches it then —, and brings the first one back: the second is left without a category, while
        // the rules now give « Courses » to any line of the label, on the private account of Alice too.
        $chosen = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -1000);
        $this->chosen($this->bob, $chosen, $this->common('food.groceries'));
        $chosen->delete();
        $left = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -400);
        Transaction::withTrashed()->findOrFail($chosen->id)->restore();
        $this->assertSame([['food.groceries', 'manual'], [null, null]], [$this->stored($chosen), $this->stored($left)]);
        $out = self::group('ZED BOUTIQUE', -1);
        $proposal = 'Proposition : vous avez déjà choisi cette catégorie';

        // Neither Alice nor Bob chose anything for the label on a private account: nothing is put forward to them.
        foreach ([$this->alice, $this->bob] as $reader) {
            $this->queue($reader)->assertSee('ZED BOUTIQUE')->assertSet("picked.{$out}", null)->assertDontSee($proposal)->assertDontSee('seront classée(s)');
        }

        // Once Alice makes that choice on her private account, it is put forward to her — and to her alone.
        $this->chosen($this->alice, $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -2000), $this->common('food.groceries'));
        $this->queue($this->alice)->assertSet("picked.{$out}", $this->common('food.groceries')->id)->assertSee($proposal);
        $this->queue($this->bob)->assertSet("picked.{$out}", null)->assertDontSee($proposal);
        $this->assertSame([null, null], $this->stored($left));
    }

    public function test_a_group_that_changed_since_it_was_told_is_told_again_before_anything_is_written(): void
    {
        $first = $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -1000);
        $learnt = $this->line($this->alice, $this->courant, 'ZED BOUTIQUE', -2000);
        $this->chosen($this->alice, $first, $this->common('food.groceries'));
        $jointOne = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -400);
        $out = self::group('ZED BOUTIQUE', -1);
        $restaurants = $this->common('food.restaurants');

        $page = $this->queue($this->alice)->set("picked.{$out}", $restaurants->id)
            ->assertSee('1 opération(s) seront classée(s) en « Alimentation › Restaurants et cafés ». 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.');

        // Meanwhile Bob records another line of the label on the joint account: the group is no longer the one told.
        $jointTwo = $this->line($this->bob, $this->joint, 'ZED BOUTIQUE', -600);
        $this->actingAs($this->alice);
        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasErrors(["group.{$out}"])
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Restaurants et cafés ». 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.')
            ->assertSet('notice', null);
        foreach ([$jointOne, $jointTwo] as $line) {
            $this->assertSame([null, null], $this->stored($line));
        }
        $this->assertSame(['food.groceries', 'learned'], $this->stored($learnt));

        // Meanwhile again, Alice classifies by hand the line that would have lost its category: the choice no longer
        // changes any other line, and says so before it is made.
        $this->chosen($this->alice, $learnt, $this->common('food.groceries'));
        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasErrors(["group.{$out}"])
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Restaurants et cafés ». Aucune autre opération ne changera, contrairement à ce qui était annoncé. Validez de nouveau pour l’enregistrer.');
        $this->assertSame([null, null], $this->stored($jointOne));

        // Validated again, it is made as told.
        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasNoErrors()
            ->assertSet('notice', '2 opération(s) classée(s) en « Alimentation › Restaurants et cafés ».');
        $this->assertSame(['food.restaurants', 'manual'], $this->stored($jointOne));
        $this->assertSame(['food.restaurants', 'manual'], $this->stored($jointTwo));
        $this->assertSame(['food.groceries', 'manual'], $this->stored($learnt));
    }

    public function test_a_forged_request_classifies_nothing_it_was_not_told_and_nothing_its_sender_does_not_see(): void
    {
        $lines = $this->household();
        $out = self::group('ZED BOUTIQUE', -1);
        $courses = $this->common('food.groceries');
        $restaurants = $this->common('food.restaurants');
        $bobsOwn = $this->privateCategory($this->bob, 'Affaires de Bob');
        $archived = $this->common('leisure.sport');
        $archived->archived_at = now();
        $archived->save();

        // A category chosen and the button, sent in one request: the page has told nothing of that choice yet.
        $page = $this->queue($this->alice)->set("picked.{$out}", $courses->id);
        $page->update(calls: [['method' => 'classify', 'params' => ['ZED BOUTIQUE', -1], 'path' => '']], updates: ["picked.{$out}" => $restaurants->id]);
        $page->assertHasErrors(["group.{$out}"])->assertSee('Validez de nouveau pour l’enregistrer.');
        $this->assertSame([null, null], $this->stored($lines['out1']));
        // The same request twice in one go: the first refusal tells nothing to the second.
        $page->set("picked.{$out}", $courses->id);
        $twice = [['method' => 'classify', 'params' => ['ZED BOUTIQUE', -1], 'path' => ''], ['method' => 'classify', 'params' => ['ZED BOUTIQUE', -1], 'path' => '']];
        $page->update(calls: $twice, updates: ["picked.{$out}" => $restaurants->id]);
        $this->assertSame([null, null], $this->stored($lines['out1']));

        // What the page told is not something a browser writes.
        try {
            $page->set('told', ["group:{$out}" => ['for' => 'x', 'does' => [4, [0, 0, 0]]]]);
            $this->fail('The page let a browser write what it had told.');
        } catch (CannotUpdateLockedPropertyException) {
            $this->assertSame([null, null], $this->stored($lines['out1']));
        }

        // A category the sender does not see, one that is archived, a text that names none: no category is chosen.
        foreach ([$bobsOwn->id, $archived->id, 'x', ['x'], 12, true] as $forged) {
            $this->queue($this->alice)->set("picked.{$out}", $forged)->call('classify', 'ZED BOUTIQUE', -1)
                ->assertHasErrors(["group.{$out}"])->assertSee('Choisissez la catégorie à donner à ces opérations.');
        }
        $this->assertSame([null, null], $this->stored($lines['out1']));

        // A label the sender sees no line of — the one of another member's account, or none at all —, a direction or
        // a key that are none: nothing is found.
        $this->line($this->bob, $this->bobs, 'SEUL CHEZ BOB', -100);
        $unseen = self::group('SEUL CHEZ BOB', -1);
        $page = $this->queue($this->alice);
        $page->update(calls: [['method' => 'classify', 'params' => ['SEUL CHEZ BOB', -1], 'path' => '']], updates: ["picked.{$unseen}" => $courses->id]);
        $page->assertHasErrors(['queue'])->assertSee('Ces opérations ne sont plus à catégoriser : rien n’a été enregistré.')->assertDontSee('SEUL CHEZ BOB');
        // Said in the same words of a label that nobody has.
        $page->call('classify', 'LIBELLE DE PERSONNE', -1)->assertHasErrors(['queue'])->assertSee('Ces opérations ne sont plus à catégoriser : rien n’a été enregistré.');
        $this->assertSame([null], DB::table('transactions')->where('label', 'SEUL CHEZ BOB')->pluck('category_id')->all());
        foreach ([['ZED BOUTIQUE', 2], ['ZED BOUTIQUE', '-1'], ['ZED BOUTIQUE', null], ['', -1], [null, -1], [['ZED BOUTIQUE'], -1], ["\xff", -1]] as [$key, $direction]) {
            $this->queue($this->alice)->set("picked.{$out}", $courses->id)->call('classify', $key, $direction)->assertNotFound();
        }
        $this->assertSame([null, null], $this->stored($lines['out1']));
    }

    public function test_the_groups_are_listed_twenty_a_page_and_the_lines_without_a_key_are_counted_apart(): void
    {
        // 21 labels, the first with two lines; a label that holds no letter nor figure gives no key.
        $this->line($this->alice, $this->courant, 'LABEL AA', -100);
        foreach (range('A', 'U') as $letter) {
            $this->line($this->alice, $this->courant, "LABEL A{$letter}", -100);
        }
        $this->line($this->alice, $this->courant, '***', -100);

        $page = $this->queue($this->alice)
            ->assertSee('23 opérations sans catégorie · 21 groupes par libellé')
            ->assertSee('Groupes 1 à 20 sur 21 · page 1 sur 2')
            ->assertSee('1 opération dont le libellé ne permet aucun regroupement')
            ->assertSee('2 opérations · -2,00'.self::NBSP.'€')
            ->assertDontSee('LABEL AU');
        $page->call('nextPage')->assertSee('Groupes 21 à 21 sur 21 · page 2 sur 2')->assertSee('LABEL AU')->assertDontSee('LABEL AA');

        // The last group of the last page classified: the page before is shown.
        $last = self::group('LABEL AU', -1);
        $page->set("picked.{$last}", $this->common('food.groceries')->id)->call('classify', 'LABEL AU', -1)->assertHasNoErrors()
            ->assertSee('Groupes 1 à 20 sur 20 · page 1 sur 1')->assertSee('1 opération(s) classée(s) en « Alimentation › Courses ».');
    }

    public function test_the_page_is_reached_from_the_tab_and_by_members_only(): void
    {
        $this->get('/transactions/a-categoriser')->assertRedirect('/login');
        $this->household();
        $this->actingAs($this->alice)->get('/transactions/a-categoriser')->assertOk()
            ->assertSee('Par libellé (du plus fréquent au plus rare)')
            // The explanation sits behind the heading's « ⓘ » (owner's reception, 2026-12-24); what a choice does stays under each group.
            ->assertSee('aria-label="Explication : Par libellé"', false)
            ->assertSee('Ce que fera un choix est annoncé sous le groupe, avant sa validation.')
            ->assertSee('href="'.route('uncategorised').'" aria-current="page"', false)
            ->assertSee('Voir ces opérations une à une');
        // The register still lists these lines one by one, under the same tab.
        $this->actingAs($this->alice)->get('/transactions?categorie=none')->assertOk()->assertSee('href="'.route('uncategorised').'"', false);
    }
}
