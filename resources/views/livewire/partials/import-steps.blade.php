{{-- The four steps of an import (DESIGN.md §4.4): the current one, those done, and step 2 that an OFX file does not need.
     The current step is told in words: aria-current is kept for the page of the menu (LayoutTest). --}}
@php($names = [1 => 'Fichier', 2 => 'Colonnes et réglages', 3 => 'Vérification', 4 => 'Rapport'])
<ol class="steps" aria-label="Étapes de l’import">
    @foreach ($names as $number => $name)
        @php($skipped = $number === 2 && ($format ?? 'csv') === 'ofx')
        <li @class(['done' => $number < $step && ! $skipped, 'skipped' => $skipped, 'now' => $number === $step])>
            <span>{{ $name }}@if ($skipped)<span class="sr"> : sans objet pour un fichier OFX</span>@elseif ($number < $step)<span class="sr"> : faite</span>@elseif ($number === $step)<span class="sr"> : étape en cours</span>@endif</span>
        </li>
    @endforeach
</ol>
