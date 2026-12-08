<?php

namespace Tests\Feature\Interface;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * UX-01, REQ-27: an error is said in French, with what to do next, on a page of the application — never the
 * English page of the framework, never a word of what failed inside. The page carries no navigation and reads
 * nothing, so that it shows even when the database does not answer. Titles and sentences are written out here.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // What the application answers when a request ends with a given status, whatever raised it.
        Route::middleware('web')->get('/_erreur/{code}', fn (string $code) => abort((int) $code));
    }

    /** @return array<string, array{int, string, string}> */
    public static function errors(): array
    {
        return [
            'not signed in' => [401, 'Connexion requise', 'Connectez-vous pour consulter cette page.'],
            'the framework has an English page for it' => [402, 'Demande refusée', 'Cette demande n’a pas pu être traitée.'],
            'forbidden' => [403, 'Accès refusé', 'Vous n’avez pas le droit de consulter cette page ou de faire cette action.'],
            'not found' => [404, 'Page introuvable', 'Cette page n’existe pas ou n’est plus disponible.'],
            'wrong method' => [405, 'Action impossible à cette adresse', 'Cette adresse n’accepte pas ce type de demande.'],
            'too large' => [413, 'Fichier trop volumineux', 'Ce qui a été envoyé dépasse la taille que le serveur accepte.'],
            'expired' => [419, 'Page expirée', 'Par sécurité, cette page a expiré : rien n’a été enregistré.'],
            'too many requests' => [429, 'Trop de demandes', 'Patientez une minute avant de recommencer.'],
            'any other refusal' => [418, 'Demande refusée', 'Cette demande n’a pas pu être traitée.'],
            'failure' => [500, 'Erreur du serveur', 'ce que vous veniez de demander n’a peut-être pas été enregistré'],
            'maintenance' => [503, 'Maintenance en cours', 'Réessayez dans quelques minutes.'],
            'any other failure' => [502, 'Erreur du serveur', 'prévenez la personne qui administre l’installation'],
        ];
    }

    #[DataProvider('errors')]
    public function test_an_error_is_said_in_french_with_what_to_do_next(int $code, string $title, string $sentence): void
    {
        $this->get('/_erreur/'.$code)->assertStatus($code)
            ->assertSee('<html lang="fr">', false)
            ->assertSee('<title>'.$title.' — SimpleBudget</title>', false)
            ->assertSee('<h1>'.$title.'</h1>', false)
            ->assertSee($sentence)
            ->assertSee('Erreur '.$code)
            ->assertSee('<a href="'.route('home').'" class="btn">Revenir à l’accueil</a>', false);
    }

    public function test_the_errors_the_application_really_raises_get_that_page(): void
    {
        $member = User::factory()->create();

        // An address that leads nowhere, for a visitor and for a member.
        $this->get('/nothing-here')->assertNotFound()->assertSee('<h1>Page introuvable</h1>', false);
        $this->actingAs($member)->get('/nothing-here')->assertNotFound()->assertSee('<h1>Page introuvable</h1>', false);
        // A page of the administration, for a member who is no administrator.
        $this->actingAs($member)->get('/administration/utilisateurs')->assertForbidden()->assertSee('<h1>Accès refusé</h1>', false);
        // An address asked the wrong way: signing out is a form that is sent.
        $this->actingAs($member)->get('/logout')->assertStatus(405)->assertSee('<h1>Action impossible à cette adresse</h1>', false);
        // A record that is not there — the answer the application also gives for what belongs to someone else.
        $this->actingAs($member)->get('/imports/00000000-0000-4000-8000-000000000000')->assertNotFound()->assertSee('<h1>Page introuvable</h1>', false);
    }

    public function test_a_failure_says_nothing_of_what_failed(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_panne', fn () => throw new RuntimeException('Détail interne à ne jamais montrer'));

        $this->get('/_panne')->assertStatus(500)
            ->assertSee('<h1>Erreur du serveur</h1>', false)
            ->assertSee('Erreur 500')
            ->assertDontSee('Détail interne à ne jamais montrer');
    }

    public function test_an_error_page_carries_no_navigation_and_reads_nothing(): void
    {
        // Someone signed in, with what the frame of the other pages would read: an account, a line to categorise.
        $member = User::factory()->create(['name' => 'Alice Martin']);
        Transaction::factory()->on(Account::factory()->ownedBy($member)->create(['name' => 'Courant Alice']))->create();
        $this->actingAs($member)->get('/exports')->assertOk()->assertSee('Navigation principale')->assertSee('Courant Alice')->assertSee('Alice Martin');

        // Signed in the way a browser is: by the session alone, nobody read yet. Asking who is there is a query.
        Auth::forgetGuards();
        session()->put(Auth::guard('web')->getName(), $member->id);

        DB::enableQueryLog();
        $page = view('errors.503', ['exception' => new HttpException(503)])->render();

        $this->assertSame([], DB::getQueryLog());
        $this->assertStringContainsString('<h1>Maintenance en cours</h1>', $page);
        foreach (['<nav', '<aside', '<header', 'Navigation principale', 'Courant Alice', 'Alice Martin'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }

        // The control: the same question asked here is seen by this test, so the page did not ask it.
        $this->assertTrue(Auth::check());
        $this->assertCount(1, DB::getQueryLog());
        $this->assertStringContainsString('"users"', DB::getQueryLog()[0]['query']);
    }
}
