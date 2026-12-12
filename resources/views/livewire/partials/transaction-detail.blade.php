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
    <div>
        {{-- The name of the field it is, when there is one. --}}
        <dt>@if ($categorisable)<label for="detail-category">Catégorie</label>@else Catégorie @endif</dt>
        <dd>
            @if ($categorisable)
                <select id="detail-category" wire:change="categorise('{{ $line->id }}', $event.target.value)">
                    <option value="" @selected($line->category === null)>{{ $line->category === null ? 'Non catégorisée' : 'Automatique (rendre le choix aux règles)' }}</option>
                    @foreach ($categoryGroups as $kind => $title)
                        <optgroup label="{{ $title }}">
                            {{-- On a joint account, only what every member sees. --}}
                            @foreach (($choices[$kind] ?? collect())->filter(fn ($option) => $option->isCommon() || ! $line->account->isJoint()) as $option)
                                <option value="{{ $option->id }}" @selected($line->category_id === $option->id)>{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @if ($line->category) <span class="hint">{{ $line->category_source->label() }}</span> @endif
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
