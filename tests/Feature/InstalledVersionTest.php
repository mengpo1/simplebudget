<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REQ-03 (updates): the installed version is the one line of the VERSION file, and a signed-in person reads it at the
 * foot of every page — what to quote when asking for help or before an update. Nobody else is told.
 */
class InstalledVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_version_of_the_file_is_shown_at_the_foot_of_a_page_to_a_signed_in_person_only(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 2).'/VERSION');
        $this->assertMatchesRegularExpression('/\A\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?\n\z/', $file, 'One line: a version number.');
        $version = rtrim($file, "\n");

        $this->actingAs(User::factory()->create())->get('/profil/securite')->assertOk()
            ->assertSee('<footer class="version">SimpleBudget '.$version.'</footer>', false);

        auth()->logout();
        $this->get('/login')->assertOk()->assertDontSee($version)->assertDontSee('<footer', false);
    }
}
