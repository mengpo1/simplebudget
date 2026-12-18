<?php

namespace Tests\Feature\Interface;

use App\Imports\CsvReader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use ReflectionClassConstant;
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
        $this->assertSame('<button type="submit" class="secondary">Filtrer</button>', $this->rendered('<x-button type="submit" class="secondary">Filtrer</x-button>'));
        $this->assertSame(
            '<button type="button" class="danger" wire:click="remove">Supprimer</button>',
            $this->rendered('<x-button class="danger" wire:click="remove">Supprimer</x-button>'),
        );
        $this->assertSame('<a href="/comptes" class="btn">Créer un compte</a>', $this->rendered('<x-button href="/comptes">Créer un compte</x-button>'));
        $this->assertSame('<a href="/" class="btn secondary">Annuler</a>', $this->rendered('<x-button href="/" class="secondary">Annuler</x-button>'));
    }

    public function test_a_card_frames_a_part_of_the_page_under_its_heading(): void
    {
        $this->assertSame('<section class="card"><h2>Foyers</h2><p>Aucun.</p></section>', $this->rendered('<x-card title="Foyers"><p>Aucun.</p></x-card>'));
        $this->assertSame('<section class="card wide" id="aide"><p>Texte.</p></section>', $this->rendered('<x-card class="wide" id="aide"><p>Texte.</p></x-card>'));
    }

    public function test_a_field_is_read_with_its_label_and_what_was_refused(): void
    {
        $this->assertSame(
            '<div class="field"><label for="username">Identifiant</label><input id="username" name="username" type="text" autocomplete="username" required="required"></div>',
            $this->rendered('<x-field label="Identifiant" name="username" autocomplete="username" required />'),
        );
        // The refusal is tied to the field, which announces it. What was refused reaches every view the way the
        // session middleware gives it: shared, not handed to one view.
        View::share('errors', (new ViewErrorBag)->put('default', new MessageBag(['code' => ['Ce code n’est pas valide.']])));
        $this->assertSame(
            '<div class="field"><label for="code">Code</label>'
            .'<input id="code" name="code" type="text" aria-describedby="code-erreur" aria-invalid="true" inputmode="numeric">'
            .'<p class="error" id="code-erreur" role="alert">Ce code n’est pas valide.</p></div>',
            $this->rendered('<x-field label="Code" name="code" inputmode="numeric" />'),
        );
        // A refusal given by the page takes the place of the one found under the name of the field; none is none.
        $this->assertStringContainsString('role="alert">Mot de passe actuel incorrect.</p>', $this->rendered('<x-field label="Mot de passe" name="password" type="password" error="Mot de passe actuel incorrect." />'));
        $none = $this->rendered('<x-field label="Code" name="code" error="" />');
        $this->assertStringNotContainsString('aria-invalid', $none);
        $this->assertStringNotContainsString('aria-describedby', $none);
        // What was typed is written as text, whatever it is.
        $this->assertStringContainsString('value="&lt;b&gt;&quot;"', $this->rendered('<x-field label="Nom" name="name" :value="$typed" />', ['typed' => '<b>"']));
    }

    public function test_a_table_keeps_its_name_and_scrolls_in_a_frame_the_keyboard_reaches(): void
    {
        $this->assertSame(
            '<div class="scroll" role="region" aria-label="Utilisateurs du foyer" tabindex="0"><table style="--c1: &quot;Nom&quot;;" class="labelled plain">'
            .'<caption class="sr">Utilisateurs du foyer</caption><thead><tr><th>Nom</th></tr></thead></table></div>',
            $this->rendered('<x-table label="Utilisateurs du foyer" class="plain"><thead><tr><th>Nom</th></tr></thead></x-table>'),
        );
    }

    public function test_a_table_hands_the_heading_of_each_column_to_the_narrow_screen_that_piles_its_rows(): void
    {
        // As the table writes them: tags left out, spaces gathered. A column without a heading says it has none: the
        // following ones keep their rank, and a table inside a cell never borrows the heading of the table around it.
        $table = $this->rendered('<x-table label="Opérations"><thead><tr><th><button type="button">Date ▼</button></th><th></th>'
            .'<th class="amount">Solde   aujourd\'hui</th><th><span class="sr">Actions</span></th></tr></thead><tbody><tr><td>01/02/2026</td></tr></tbody></x-table>');

        $this->assertStringContainsString('<table style="--c1: &quot;Date ▼&quot;; --c2: none; --c3: &quot;Solde aujourd&#039;hui&quot;; --c4: &quot;Actions&quot;;" class="labelled">', $table);
        // No cell is rewritten.
        $this->assertStringContainsString('<tbody><tr><td>01/02/2026</td></tr></tbody>', $table);
    }

    public function test_a_heading_writes_nothing_but_its_text_in_the_style_of_its_table(): void
    {
        // A heading can carry a name that was typed: a quote or a backslash in it stays inside the text.
        $table = $this->rendered('<x-table label="Totaux"><thead><tr><th>{{ $name }}</th></tr></thead></x-table>', ['name' => 'a"; color: red; --x: "\\']);

        $this->assertStringContainsString('<table style="--c1: &quot;a\\&quot;; color: red; --x: \\&quot;\\\\&quot;;" class="labelled">', $table);
    }

    public function test_a_table_without_a_row_of_headings_hands_none_over(): void
    {
        // Not even those of a table written inside one of its cells.
        $table = $this->rendered('<x-table label="Rapport"><tbody><tr><th>Lignes</th><td>40</td></tr><tr><td>'
            .'<x-table label="Détail"><thead><tr><th>Date</th></tr></thead></x-table></td></tr></tbody></x-table>');

        $this->assertStringStartsWith('<div class="scroll" role="region" aria-label="Rapport" tabindex="0"><table><caption class="sr">Rapport</caption>', $table);
        $this->assertStringContainsString('<table style="--c1: &quot;Date&quot;;" class="labelled"><caption class="sr">Détail</caption>', $table);
    }

    public function test_every_table_of_the_application_has_the_headings_a_narrow_screen_writes(): void
    {
        // Without a row of headings, the rows of a table would be piled with no name on their values. One table has
        // none: the comparison of an import with the register, where each figure sits beside its name in the same row.
        $without = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            preg_match_all('/<x-table\b(?:[^>"]|"[^"]*")*>(?!\s*<thead>)/u', $view->getContents(), $found);
            foreach ($found[0] as $tag) {
                $without[] = $view->getRelativePathname().' '.$tag;
            }
        }

        $this->assertSame(['livewire/import-page.blade.php <x-table class="summary" label="Comparaison avec le registre">'], $without);
    }

    public function test_the_headings_of_every_table_are_one_row_of_plain_cells(): void
    {
        // The component numbers the headings as it meets them: a second row, or a heading across several columns,
        // would put a wrong name before the values of a piled row.
        $misread = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            preg_match_all('/<x-table\b(?:[^>"]|"[^"]*")*>\s*<thead>(.*?)<\/thead>/su', $view->getContents(), $found);
            foreach ($found[1] as $headings) {
                if (substr_count($headings, '<tr') !== 1 || str_contains($headings, 'colspan')) {
                    $misread[] = $view->getRelativePathname().' '.trim($headings);
                }
            }
        }

        $this->assertSame([], $misread);
    }

    public function test_the_stylesheet_writes_a_heading_before_every_column_a_table_can_have(): void
    {
        // The widest table is the beginning of an imported file, shown as it is read: as many columns as the reader
        // accepts. The widest of the others has thirteen.
        $columns = (new ReflectionClassConstant(CsvReader::class, 'MAX_COLUMNS'))->getValue();
        $styles = (string) file_get_contents(public_path('css/app.css'));

        $this->assertGreaterThanOrEqual(13, $columns);
        foreach (range(1, $columns) as $column) {
            $this->assertStringContainsString(".labelled > * > tr > td:nth-child({$column})::before { content: var(--c{$column}); }", $styles);
        }
    }

    public function test_every_table_of_the_application_goes_through_that_component(): void
    {
        // A table written by hand would have no frame and no heading handed over: on a narrow screen it would widen the
        // page or pile its rows without a name on their values.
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

    public function test_a_message_says_what_was_done_by_a_pictogram_and_by_words_without_interrupting(): void
    {
        $this->assertSame('<div class="msg success" role="status">[svg]<div>Mot de passe modifié.</div></div>', $this->rendered('<x-message>Mot de passe modifié.</x-message>'));
    }

    public function test_a_message_of_another_kind_keeps_its_pictogram_and_says_itself_how_it_is_announced(): void
    {
        // What the page points out, what must be read before going on, what cannot be done: none is announced as
        // a success would be; each takes the role it is given, or leaves it to one of its sentences.
        $this->assertSame('<div class="msg info" role="status">[svg]<div>Le séparateur est une espace.</div></div>', $this->rendered('<x-message type="info" role="status">Le séparateur est une espace.</x-message>'));
        $this->assertSame('<div class="msg warning">[svg]<div><p role="alert">Deux lignes illisibles.</p></div></div>', $this->rendered('<x-message type="warning"><p role="alert">Deux lignes illisibles.</p></x-message>'));
        $this->assertSame('<div class="msg error" role="alert">[svg]<div>Rien à confirmer.</div></div>', $this->rendered('<x-message type="error" role="alert">Rien à confirmer.</x-message>'));
        // The pictogram of each kind is drawn: a kind outside the four is a mistake of the page, said as one.
        $this->expectExceptionMessageMatches('/Undefined array key "no-such-kind"/');
        $this->blade('<x-message type="no-such-kind">Texte</x-message>');
    }

    public function test_an_explanation_opens_from_its_button_by_html_alone_and_is_named_after_what_it_explains(): void
    {
        // UX-08 reception, REC-004: a button that opens a popover — no script —, named for the reader who does not see the « ⓘ ».
        $id = 'info-'.substr(md5('Solde des flux|Entrées <strong>moins</strong> sorties.'), 0, 12);
        $this->assertSame(
            '<span class="info"><button type="button" class="info-btn" popovertarget="'.$id.'" aria-label="Explication : Solde des flux">[svg]</button><span id="'.$id.'" popover class="info-pop">Entrées <strong>moins</strong> sorties.</span></span>',
            $this->rendered('<x-info label="Solde des flux">Entrées <strong>moins</strong> sorties.</x-info>'),
        );
        // The same explanation twice on a page takes an id of its own; a name is written as text, never as markup.
        $this->assertStringContainsString('popovertarget="info-ligne-1" aria-label="Explication : A &lt;b&gt;">[svg]<', $this->rendered('<x-info label="A <b>" id="info-ligne-1">B</x-info>'));
        $this->assertStringContainsString('<span id="info-ligne-1" popover', $this->rendered('<x-info label="A" id="info-ligne-1">B</x-info>'));
        // The definitions of the home page keep their « ? » (owner's choice R2-B): a mark the reader sees, a
        // definition named as one for the reader who does not.
        $this->assertSame(
            '<span class="info"><button type="button" class="info-btn question" popovertarget="info-def" aria-label="Définition : Reste à vivre"><span aria-hidden="true">?</span></button><span id="info-def" popover class="info-pop">Ce qui reste.</span></span>',
            $this->rendered('<x-info mark="question" label="Reste à vivre" id="info-def">Ce qui reste.</x-info>'),
        );
    }

    public function test_a_menu_of_other_actions_opens_from_a_named_button_by_html_alone(): void
    {
        // UX-08 reception, REC-007: the less frequent actions of a row behind one button that says what it opens
        // and for what — a pictogram never alone, each action keeping its words.
        $this->assertSame(
            '<div class="more-actions"><button type="button" class="secondary more-btn" popovertarget="actions-1" aria-label="Autres actions : Livret &lt;A&gt;">[svg] Autres actions</button><div id="actions-1" popover class="actions-pop"><button type="button">[svg] Archiver</button></div></div>',
            $this->rendered('<x-actions-menu id="actions-1" name="Livret <A>"><button type="button"><x-icon name="archive" />Archiver</button></x-actions-menu>'),
        );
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
