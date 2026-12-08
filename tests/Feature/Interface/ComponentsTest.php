<?php

namespace Tests\Feature\Interface;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * UX-01 (DESIGN.md §5.2): the base components — button, card, field, table, badge, message. Each says what it
 * is to someone who does not see it: a state is never carried by a colour alone, a refusal is tied to its
 * field, a table keeps its headings and its name. What is expected is written out as the page receives it.
 */
class ComponentsTest extends TestCase
{
    /**
     * One line, for a comparison that does not depend on how the component is laid out in its file: no space
     * between two elements nor before the end of a tag, and a pictogram reduced to a mark.
     *
     * @param  array<string, mixed>  $data
     */
    private function rendered(string $template, array $data = []): string
    {
        return trim((string) preg_replace(['/\s+/u', '/> </', '/ >/', '/<svg.*?<\/svg>/u'], [' ', '><', '>', '[svg]'], (string) $this->blade($template, $data)));
    }

    public function test_a_button_does_something_and_a_link_that_looks_like_one_goes_somewhere(): void
    {
        $this->assertSame('<button type="button">Ajouter</button>', $this->rendered('<x-button>Ajouter</x-button>'));
        $this->assertSame('<button type="submit" class="secondary">Filtrer</button>', $this->rendered('<x-button type="submit" variant="secondary">Filtrer</x-button>'));
        $this->assertSame(
            '<button type="button" class="danger" wire:click="remove">Supprimer</button>',
            $this->rendered('<x-button variant="danger" wire:click="remove">Supprimer</x-button>'),
        );
        $this->assertSame('<a href="/comptes" class="btn">Créer un compte</a>', $this->rendered('<x-button href="/comptes">Créer un compte</x-button>'));
        $this->assertSame('<a href="/" class="btn secondary">Annuler</a>', $this->rendered('<x-button href="/" variant="secondary">Annuler</x-button>'));
    }

    public function test_a_card_frames_a_part_of_the_page_under_its_heading(): void
    {
        $this->assertSame('<section class="card"><h2>Foyers</h2><p>Aucun.</p></section>', $this->rendered('<x-card title="Foyers"><p>Aucun.</p></x-card>'));
        $this->assertSame('<section class="card wide" id="aide"><p>Texte.</p></section>', $this->rendered('<x-card class="wide" id="aide"><p>Texte.</p></x-card>'));
    }

    public function test_a_field_is_read_with_its_label_its_help_and_what_was_refused(): void
    {
        $this->assertSame(
            '<div class="field"><label for="username">Identifiant</label><input id="username" name="username" type="text" autocomplete="username" required="required"></div>',
            $this->rendered('<x-field label="Identifiant" name="username" autocomplete="username" required />'),
        );
        // The help is tied to the field, and so is the refusal — which the field itself announces. What was
        // refused reaches every view the way the session middleware gives it: shared, not handed to one view.
        View::share('errors', (new ViewErrorBag)->put('default', new MessageBag(['code' => ['Ce code n’est pas valide.']])));
        $this->assertSame(
            '<div class="field"><label for="code-2fa">Code</label>'
            .'<input id="code-2fa" name="code" type="text" aria-describedby="code-2fa-aide code-2fa-erreur" aria-invalid="true" inputmode="numeric">'
            .'<p class="hint" id="code-2fa-aide">Six chiffres.</p><p class="error" id="code-2fa-erreur" role="alert">Ce code n’est pas valide.</p></div>',
            $this->rendered('<x-field label="Code" name="code" id="code-2fa" hint="Six chiffres." inputmode="numeric" />'),
        );
        // A refusal given by the page takes the place of the one found under the name of the field; none is none.
        $this->assertStringContainsString('role="alert">Mot de passe actuel incorrect.</p>', $this->rendered('<x-field label="Mot de passe" name="password" type="password" error="Mot de passe actuel incorrect." />'));
        $this->assertStringNotContainsString('aria-invalid', $this->rendered('<x-field label="Code" name="code" error="" />'));
        // What was typed is written as text, whatever it is.
        $this->assertStringContainsString('value="&lt;b&gt;&quot;"', $this->rendered('<x-field label="Nom" name="name" :value="$typed" />', ['typed' => '<b>"']));
    }

    public function test_a_table_keeps_its_name_and_scrolls_in_a_frame_the_keyboard_reaches(): void
    {
        $this->assertSame(
            '<div class="scroll" role="region" aria-label="Utilisateurs du foyer" tabindex="0"><table class="plain">'
            .'<caption class="sr">Utilisateurs du foyer</caption><thead><tr><th>Nom</th></tr></thead></table></div>',
            $this->rendered('<x-table label="Utilisateurs du foyer" class="plain"><thead><tr><th>Nom</th></tr></thead></x-table>'),
        );
    }

    public function test_every_table_of_the_application_goes_through_that_component(): void
    {
        // A table written by hand would have no frame: on a narrow screen it would widen the page or lose its columns.
        $bare = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            if ($view->getRelativePathname() !== 'components/table.blade.php' && str_contains($view->getContents(), '<table')) {
                $bare[] = $view->getRelativePathname();
            }
        }

        $this->assertSame([], $bare);
    }

    public function test_a_badge_says_a_state_in_a_word(): void
    {
        $this->assertSame('<span class="badge">2FA</span>', $this->rendered('<x-badge>2FA</x-badge>'));
        $this->assertSame('<span class="badge warning">Désactivé</span>', $this->rendered('<x-badge type="warning">Désactivé</x-badge>'));
    }

    public function test_a_message_says_what_it_is_by_a_pictogram_and_interrupts_only_for_what_went_wrong(): void
    {
        foreach (['info' => 'status', 'success' => 'status', 'warning' => 'alert', 'error' => 'alert'] as $type => $role) {
            $this->assertSame(
                '<div class="msg '.$type.'" role="'.$role.'">[svg]<div>Texte du message.</div></div>',
                $this->rendered('<x-message type="'.$type.'">Texte du message.</x-message>'),
            );
        }
        $this->assertSame('<div class="msg info" role="status">[svg]<div>Par défaut.</div></div>', $this->rendered('<x-message>Par défaut.</x-message>'));
    }

    public function test_a_pictogram_is_never_read_and_never_stands_for_a_name_that_does_not_exist(): void
    {
        $icon = (string) $this->blade('<x-icon name="bell" class="big" />');

        $this->assertStringStartsWith('<svg class="i big" viewBox="0 0 24 24" aria-hidden="true" focusable="false">', trim($icon));
        // A name outside the set is a mistake of the page, said as one: nothing is drawn in its place.
        $this->expectExceptionMessageMatches('/Undefined array key "no-such-icon"/');
        $this->blade('<x-icon name="no-such-icon" />');
    }
}
