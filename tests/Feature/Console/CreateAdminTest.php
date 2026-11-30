<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'Mot de passe (12 caractères au moins)';

    public function test_the_first_administrator_is_created_from_the_command_line(): void
    {
        $this->artisan('app:create-admin', ['username' => 'Admin', 'name' => 'Camille Durand'])
            ->expectsQuestion(self::QUESTION, 'a long enough passphrase')
            ->assertSuccessful();

        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->assertTrue($admin->is_admin);
        $this->assertFalse($admin->password_change_required);
        $this->assertTrue(Hash::check('a long enough passphrase', $admin->password));
    }

    public function test_a_weak_password_or_a_taken_identifier_is_refused(): void
    {
        $this->artisan('app:create-admin', ['username' => 'admin', 'name' => 'Camille Durand'])
            ->expectsQuestion(self::QUESTION, 'short')
            ->assertFailed();
        $this->assertSame(0, User::query()->count());

        User::factory()->create(['username' => 'admin']);
        $this->artisan('app:create-admin', ['username' => 'admin', 'name' => 'Camille Durand'])
            ->expectsQuestion(self::QUESTION, 'a long enough passphrase')
            ->assertFailed();
        $this->assertSame(1, User::query()->count());
    }
}
