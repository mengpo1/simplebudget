@use('App\Finance\Money')

{{--
    The detail of one line of the register, under its row: what the row has no room for — its whole label, the
    provenance of its category, how it is split, where it comes from — and what can be done with it. Included by
    livewire/transactions with $line, what the row worked out ($nature, $natureSaid, $categorisable, $split) and
    $origin: the confirmed imports that created this line or met it again, as the reader sees them.
--}}
<dl>
    <div class="full">
        <dt>Libellé en entier</dt>
        <dd>{{ $line->label }}</dd>
    </div>
    <div>
        <dt>Date</dt>
        <dd>{{ $line->booked_on->format('d/m/Y') }}</dd>
    </div>
    <div>
        <dt>Compte</dt>
        <dd>{{ $line->account->name }}</dd>
    </div>
    <div>
        <dt>Nature</dt>
        <dd>{{ $natureSaid }}</dd>
    </div>
    {{-- A category that can be changed has a line of its own: the field in which one is searched, and what is found. --}}
    <div @class(['full' => $categorisable])>
        {{-- The name of the field it is, when there is one. --}}
        <dt>@if ($categorisable)<label for="detail-category">Catégorie</label>@else Catégorie @endif</dt>
        <dd>
            @if ($categorisable)
                <span @class(['todo' => $line->category === null])>{{ $line->category?->path() ?? 'Non catégorisée' }}</span>
                @if ($line->category) <span class="hint">{{ $line->category_source->label() }}</span> @endif
                {{-- What is typed here finds a category, as in the row; the whole list is one click away. --}}
                <span class="detail-pick">
                    <input id="detail-category" type="search" wire:model.live.debounce.250ms="categorySearch.{{ $line->id }}" wire:keydown.enter="pick('{{ $line->id }}')" placeholder="Chercher une catégorie" autocomplete="off" maxlength="80">
                    <button type="button" class="secondary" wire:click="startCategorising('{{ $line->id }}')">Toute la liste</button>
                </span>
                @if ($chooser !== null && $chooser['line']->id === $line->id)
                    @include('livewire.partials.category-chooser')
                @endif
            @else
                <span class="unknown">Sans catégorie : {{ mb_strtolower($natureSaid) }}</span>
            @endif
        </dd>
    </div>
    {{-- A common expense of the household of the reader: how it is split, or that it is not (AD-024). --}}
    @if ($split !== null)
        <div class="full">
            <dt>Répartition entre les membres du foyer</dt>
            <dd>
                @if ($split['parts'] === null)
                    Non répartie : aucune clé de répartition ne couvre sa date.
                @else
                    Répartie : {{ collect($split['parts'])->map(fn (int $part, int $member) => ($people[$member] ?? 'Ancien membre').' '.Money::format($part))->implode(', ') }}
                    ({{ $split['correction'] !== null
                        ? 'corrigée par '.($split['correction']->author?->name ?? '—').' le '.$split['correction']->created_at->format('d/m/Y')
                        : 'clé du '.$split['key']?->starts_on->format('d/m/Y') }})
                @endif
            </dd>
        </div>
    @endif
    <div class="full">
        <dt>Origine</dt>
        <dd>
            {{-- A line is created once: by an import, or in the application. Later statements may have met it again. --}}
            @if (collect($origin)->doesntContain('created', true))
                <span class="origin">{{ $nature === 'adjustment' ? 'Ajustement enregistré lors d\'un rapprochement.' : 'Saisie dans l\'application, sans fichier importé.' }}</span>
            @endif
            @foreach ($origin as $import)
                {{-- The label of the bank is said where the line no longer carries it. --}}
                <span class="origin">{{ ($import['created'] ? 'Importée' : 'Retrouvée dans un relevé importé').' le '.($import['on']?->format('d/m/Y') ?? '—').', fichier « '.$import['file'].' »'
                    .($import['cancelled'] ? ' — import annulé depuis' : '')
                    .($import['label'] !== $line->label ? ', libellé de la banque : « '.$import['label'].' »' : '').'.' }}</span>
            @endforeach
        </dd>
    </div>
</dl>
<p class="row-actions">
    <button type="button" class="secondary" wire:click="startEditing('{{ $line->id }}')">{{ $nature === 'adjustment' ? 'Historique' : 'Modifier' }}</button>
    @if ($nature === 'expense' || $line->fixed_charge)
        @php($marked = $line->isFixedCharge() || $line->fixed_charge === true)
        <button type="button" class="secondary" wire:click="markFixed('{{ $line->id }}', {{ $marked ? 'false' : 'true' }})">{{ $marked ? 'N\'est plus une charge fixe' : 'Charge fixe' }}</button>
    @endif
    @if ($nature === 'expense' && $line->amount_cents < 0)
        <x-button :href="route('recurrences', ['depuis' => $line->id])" class="secondary" title="Suivre les paiements de ce libellé comme charge fixe ou abonnement">Suivre</x-button>
    @endif
    @if ($nature === 'expense' || $line->exceptional)
        <button type="button" class="secondary" wire:click="markExceptional('{{ $line->id }}', {{ $line->exceptional ? 'false' : 'true' }})">{{ $line->exceptional ? 'N\'est plus exceptionnelle' : 'Exceptionnelle' }}</button>
    @endif
    @if ($split !== null)
        <button type="button" class="secondary" wire:click="startSplitting('{{ $line->id }}')">Corriger la répartition</button>
        @if ($split['correction'] !== null)
            <button type="button" class="secondary" wire:click="revertSplit('{{ $line->id }}')">Revenir à la clé</button>
        @endif
    @endif
    @if (in_array($nature, ['income', 'expense', 'adjustment', 'nil'], true))
        <button type="button" class="danger" wire:click="remove('{{ $line->id }}')" wire:confirm="Supprimer cette opération ? Elle pourra être restaurée.">Supprimer</button>
    @endif
    <button type="button" class="secondary" wire:click="toggleDetail('{{ $line->id }}')">Fermer</button>
</p>
