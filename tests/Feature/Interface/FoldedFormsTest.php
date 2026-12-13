<?php

namespace Tests\Feature\Interface;

use App\Livewire\Accounts;
use App\Livewire\Admin\Users;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The secondary forms of the organisation screens are folded away (UX-07, DESIGN.md §10.7): closed when the page opens,
 * open again with what was typed when a refusal must be corrected — and the browser keeps the state the reader set.
 */
class FoldedFormsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_of_a_new_account_is_folded_and_opens_on_a_refusal(): void
    {
        $user = User::factory()->create();
        $page = Livewire::actingAs($user)->test(Accounts::class);
        $this->assertStringContainsString('<details class="fold" wire:ignore.self >', $page->html());

        $page->set('new.name', '')->set('new.opening_balance', 'abc')->call('create')->assertHasErrors();
        $this->assertStringContainsString('<details class="fold" wire:ignore.self  open >', $page->html());
        $page->assertSet('new.opening_balance', 'abc');
    }

    public function test_the_form_of_a_new_user_is_folded_and_opens_on_a_refusal(): void
    {
        $admin = User::factory()->admin()->create();
        $page = Livewire::actingAs($admin)->test(Users::class);
        $this->assertStringContainsString('<details class="fold" wire:ignore.self >', $page->html());

        $page->set('name', 'Essai')->set('username', 'N’IMPORTE QUOI')->call('createUser')->assertHasErrors('username');
        $this->assertStringContainsString('<details class="fold" wire:ignore.self  open >', $page->html());
        $page->assertSet('name', 'Essai');
    }
}
