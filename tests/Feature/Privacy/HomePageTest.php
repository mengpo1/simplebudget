<?php

namespace Tests\Feature\Privacy;

use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * INV-18 at the HTTP level: what a page shows is limited to what its reader may see.
 */
class HomePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_page_lists_only_the_accounts_of_its_reader(): void
    {
        $household = Household::factory()->create();
        $alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $bob = User::factory()->inHousehold($household)->create();
        $admin = User::factory()->admin()->create();

        $alicePrivate = Account::factory()->ownedBy($alice)->opening(123456, '2026-01-01')->create(['name' => 'Courant Alice']);
        Account::factory()->ownedBy($alice)->joint()->opening(50000, '2026-01-01')->create(['name' => 'Compte commun']);
        Account::factory()->ownedBy($bob)->opening(987654, '2026-01-01')->create(['name' => 'Livret secret de Bob']);
        Account::factory()->ownedBy($alice)->opening(null, null)->create(['name' => 'Ancien compte']);
        Transaction::factory()->on($alicePrivate)->create(['amount_cents' => -3456, 'booked_on' => '2026-01-02']);

        // What is hers is looked for in the page itself, after the menu: « Accès rapide aux comptes » says the names of her
        // accounts too, and must not be what answers. What is not hers is looked for everywhere.
        $this->actingAs($alice)->get('/')
            ->assertOk()
            ->assertSeeInOrder(['<main', 'Courant Alice'], false)
            ->assertSee("1\u{202F}200,00")              // 1 234,56 - 34,56
            ->assertSeeInOrder(['<main', 'Compte commun'], false)
            ->assertSeeInOrder(['<main', 'Ancien compte'], false)
            ->assertSee('inconnu')                       // no opening balance: unknown, not 0,00
            ->assertDontSee('Livret secret de Bob')
            ->assertDontSee("9\u{202F}876,54");

        $this->actingAs($bob)->get('/')
            ->assertOk()
            ->assertSeeInOrder(['<main', 'Livret secret de Bob'], false)
            ->assertSeeInOrder(['<main', 'Compte commun'], false)
            ->assertSee('titulaire : Alice Martin')
            ->assertDontSee('Courant Alice')
            ->assertDontSee('Ancien compte');

        $this->actingAs($admin)->get('/')
            ->assertOk()
            ->assertSee('Aucun compte')
            ->assertDontSee('Courant Alice')
            ->assertDontSee('Compte commun')
            ->assertDontSee('Livret secret de Bob');
    }
}
