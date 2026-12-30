{{--
    The chooser of the category of a line (DESIGN.md §4.2; FINANCE.md R-17, R-18): the categories found for what is
    typed in the search of the line — or all those the line may take —, each a button that chooses it. The one it
    puts forward comes first, with what choosing it does to the other lines of the label, and how the line counts
    under it when it is of the other kind than its amount (R-19): told before the choice, which is made by one click
    when it is told, or when it has nothing to tell. Included by livewire/transactions with $chooser, $lineTold and
    $lineCounted, under the line or in its detail.
--}}
@php
    $line = $chooser['line'];
    $put = $chooser['put'];
    $kinds = $line->amount_cents > 0 ? ['income' => 'Revenus', 'expense' => 'Dépenses'] : ['expense' => 'Dépenses', 'income' => 'Revenus'];
@endphp
<div class="chooser" role="group" aria-label="Catégories pour l'opération {{ $line->label }}">
    <label class="inline"><input type="checkbox" wire:model.live="learnSimilar"> Appliquer aussi aux opérations similaires et apprendre ce choix</label>
    @if ($put !== null)
        <div class="put">
            <button type="button" wire:click="categorise('{{ $line->id }}', '{{ $put === 'rules' ? 'rules' : $put->id }}')" aria-describedby="line-told{{ $lineCounted !== '' ? ' line-counted' : '' }}">{{ $put === 'rules' ? 'Rendre le choix aux règles' : 'Classer en « '.$put->path().' »' }}</button>
            {{-- What this choice does to the other lines of the label, before it is made (R-18). --}}
            <p class="hint" role="status" id="line-told">
                @if ($lineTold === null)
                    S'il change d'autres opérations de même libellé, ce sera dit à la validation, avant tout enregistrement.
                @elseif ($lineTold === '')
                    <strong>Aucune autre opération ne changera.</strong>
                @else
                    <strong>{{ $lineTold }}</strong>
                @endif
            </p>
            {{-- A category of the other kind changes how the line counts (R-19), and a choice of an archived category
                 taken back cannot be made again (R-17): read before the choice is validated. --}}
            @if ($lineCounted !== '')
                <x-message type="warning" role="status" class="crossing" id="line-counted">{{ $lineCounted }}</x-message>
            @endif
        </div>
    @endif

    @if ($chooser['typed'] !== '')
        {{-- The category put forward is not listed a second time. --}}
        @php($others = $chooser['found']->reject(fn ($option) => $put instanceof \App\Models\Category && $option->id === $put->id))
        @if ($chooser['found']->isEmpty())
            <p class="hint">Aucune catégorie utilisable ici ne correspond à « {{ $chooser['typed'] }} ».</p>
        @elseif ($others->isNotEmpty() || $chooser['more'] > 0)
            <ul class="found" aria-label="Suite des catégories trouvées">
                @foreach ($others as $option)
                    <li><button type="button" class="secondary" wire:key="found-{{ $option->id }}" wire:click="categorise('{{ $line->id }}', '{{ $option->id }}')" @if ($line->category_id === $option->id) aria-current="true" @endif>{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</button></li>
                @endforeach
            </ul>
            @if ($chooser['more'] > 0)
                <p class="hint">{{ $chooser['more'] }} autre(s) catégorie(s) correspondent : précisez la recherche.</p>
            @endif
        @endif
    @else
        {{-- The whole list: by kind, a line a category — itself, then its sub-categories under their own name. --}}
        @foreach ($kinds as $kind => $title)
            @php($families = $chooser['found']->where('kind.value', $kind)->groupBy(fn ($option) => $option->parent_id ?? $option->id))
            @if ($families->isNotEmpty())
                {{-- Not a title of the page: the list under it carries the name of what it holds. --}}
                <p class="kind">{{ $title }}</p>
                <ul class="families" aria-label="Catégories de {{ mb_strtolower($title) }}">
                    @foreach ($families as $family)
                        {{-- A sub-category whose category cannot be chosen here is named whole. --}}
                        @php($headed = $family->first()->parent_id === null)
                        <li>
                            @foreach ($family as $option)
                                <button type="button" @class(['secondary', 'head' => $option->parent_id === null]) wire:key="found-{{ $option->id }}" wire:click="categorise('{{ $line->id }}', '{{ $option->id }}')" title="{{ $option->path() }}" @if ($line->category_id === $option->id) aria-current="true" @endif>{{ $headed ? $option->name : $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</button>
                            @endforeach
                        </li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    @endif

    <div class="actions">
        @if ($line->category_source?->isManual() === true && $put !== 'rules')
            <button type="button" class="link" wire:click="categorise('{{ $line->id }}', 'rules')">Rendre le choix aux règles automatiques</button>
        @endif
        <button type="button" class="link" wire:click="stopCategorising">Fermer</button>
    </div>
</div>
