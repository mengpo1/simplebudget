<div>
    <div class="with-info">
        <h1>Catégories</h1>
        <x-info label="Catégories">Chaque opération porte une catégorie au plus. Les catégories <strong>communes</strong> sont vues et modifiables
            par tous les membres de votre foyer, et seules utilisables sur les comptes joints. Vos catégories <strong>privées</strong>
            ne sont vues que de vous et ne servent que sur vos comptes privés. Une catégorie s'archive, sans rien changer aux
            opérations qui la portent ; elle ne se supprime pas.</x-info>
    </div>

    <x-result :message="$notice" />

    {{-- Folded away until asked for, by the browser alone (details, no script). Livewire leaves the element itself as
         the reader set it — open or closed — and only renews what is in it: a refusal never folds the form away. --}}
    <details class="fold" wire:ignore.self>
        <summary class="btn"><x-icon name="plus" />Nouvelle catégorie</summary>
        <form wire:submit="add" class="card">
            <div class="row">
                <div class="wide">
                    <label for="category-name">Nom</label>
                    <input id="category-name" type="text" wire:model="entry.name" maxlength="80" required
                        @error('entry.name') aria-invalid="true" aria-describedby="category-name-error" @enderror>
                    @error('entry.name') <p class="error" id="category-name-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="category-kind">Genre</label>
                    <select id="category-kind" wire:model.live="entry.kind"
                        @error('entry.kind') aria-invalid="true" aria-describedby="category-kind-error" @enderror>
                        <option value="expense">Dépenses</option>
                        <option value="income">Revenus</option>
                    </select>
                    @error('entry.kind') <p class="error" id="category-kind-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="category-parent">Sous-catégorie de</label>
                    <select id="category-parent" wire:model="entry.parent"
                        @error('entry.parent') aria-invalid="true" aria-describedby="category-parent-error" @enderror>
                        <option value="">— (catégorie de premier niveau)</option>
                        @foreach ($parents as $parent)
                            <option value="{{ $parent->id }}">{{ $parent->name }}{{ $parent->isCommon() ? '' : ' (privée)' }}</option>
                        @endforeach
                    </select>
                    @error('entry.parent') <p class="error" id="category-parent-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="category-sharing">Partage</label>
                    <select id="category-sharing" wire:model="entry.sharing"
                        @error('entry.sharing') aria-invalid="true" aria-describedby="category-sharing-error" @enderror>
                        @if ($hasHousehold)
                            <option value="common">Commune au foyer</option>
                        @endif
                        <option value="private">Privée</option>
                    </select>
                    @error('entry.sharing') <p class="error" id="category-sharing-error" role="alert">{{ $message }}</p> @enderror
                    {{-- Who will see it is said where it is chosen, not only behind the « ⓘ » of the page (UX-08 reception review). --}}
                    @if ($hasHousehold)
                        <p class="hint">Commune : vue et modifiable par les membres du foyer. Privée : vous seul.</p>
                    @endif
                </div>
            </div>
            <button type="submit">Créer</button>
        </form>
    </details>

    @if ($archivedCount > 0)
        <label class="inline show-archived"><input type="checkbox" wire:model.live="showArchived"> Montrer aussi les {{ $archivedCount }} catégorie(s) archivée(s)</label>
    @endif

    {{-- Expenses and incomes apart; in each, a category is followed by the list of its sub-categories, set back under
         it. The lists say what they are: drawn without bullets, some screen readers would no longer call them lists. --}}
    @foreach (['expense' => 'Dépenses', 'income' => 'Revenus'] as $kind => $title)
        <x-card :title="$title" class="categories">
            @if ($tree[$kind]->isEmpty())
                <p class="hint">Aucune catégorie.</p>
            @else
                <ul role="list" aria-label="Catégories de {{ mb_strtolower($title) }}">
                    @foreach ($tree[$kind] as [$top, $children])
                        <li wire:key="category-{{ $top->id }}" @class(['archived' => $top->isArchived()])>
                            @include('livewire.partials.category-row', ['category' => $top])
                            @if ($children->isNotEmpty())
                                <ul role="list" aria-label="Sous-catégories de {{ $top->name }}">
                                    @foreach ($children as $child)
                                        <li wire:key="category-{{ $child->id }}" @class(['archived' => $child->isArchived()])>
                                            @include('livewire.partials.category-row', ['category' => $child])
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    @endforeach
</div>
