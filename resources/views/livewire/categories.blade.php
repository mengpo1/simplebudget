<div>
    <h1>Catégories</h1>

    <x-result :message="$notice" />

    <p class="hint">Chaque opération porte une catégorie au plus. Les catégories <strong>communes</strong> sont vues et modifiables
        par tous les membres de votre foyer, et seules utilisables sur les comptes joints. Vos catégories <strong>privées</strong>
        ne sont vues que de vous et ne servent que sur vos comptes privés. Une catégorie s'archive, sans rien changer aux
        opérations qui la portent ; elle ne se supprime pas.</p>

    <form wire:submit="add" class="card">
        <h2>Nouvelle catégorie</h2>
        <div class="row">
            <div class="wide">
                <label for="category-name">Nom</label>
                <input id="category-name" type="text" wire:model="entry.name" maxlength="80" required>
            </div>
            <div>
                <label for="category-kind">Genre</label>
                <select id="category-kind" wire:model.live="entry.kind">
                    <option value="expense">Dépenses</option>
                    <option value="income">Revenus</option>
                </select>
            </div>
            <div>
                <label for="category-parent">Sous-catégorie de</label>
                <select id="category-parent" wire:model="entry.parent">
                    <option value="">— (catégorie de premier niveau)</option>
                    @foreach ($parents as $parent)
                        <option value="{{ $parent->id }}">{{ $parent->name }}{{ $parent->isCommon() ? '' : ' (privée)' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="category-sharing">Partage</label>
                <select id="category-sharing" wire:model="entry.sharing">
                    @if ($hasHousehold)
                        <option value="common">Commune au foyer</option>
                    @endif
                    <option value="private">Privée</option>
                </select>
            </div>
            <button type="submit">Créer</button>
        </div>
        @foreach (['entry.name', 'entry.kind', 'entry.parent', 'entry.sharing'] as $field)
            @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
        @endforeach
    </form>

    @if ($archivedCount > 0)
        <label class="inline"><input type="checkbox" wire:model.live="showArchived"> Montrer aussi les {{ $archivedCount }} catégorie(s) archivée(s)</label>
    @endif
    @error('newName') <p class="error" role="alert">{{ $message }}</p> @enderror

    @foreach (['expense' => 'Dépenses', 'income' => 'Revenus'] as $kind => $title)
        <h2 style="margin-top: 1.5rem">{{ $title }}</h2>
        <x-table class="categories" :label="'Catégories de '.mb_strtolower($title)">
            <thead>
                <tr>
                    <th>Catégorie</th>
                    <th>Partage</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($tree[$kind] as [$top, $children])
                    @foreach ([$top, ...$children] as $category)
                        <tr wire:key="category-{{ $category->id }}" @class(['sub' => $category->parent_id !== null])>
                            <td>
                                @if ($renamingId === $category->id)
                                    <form wire:submit="rename" class="row">
                                        <div class="wide"><input type="text" wire:model="newName" maxlength="80" aria-label="Nouveau nom" required></div>
                                        <button type="submit">Renommer</button>
                                        <button type="button" class="secondary" wire:click="$set('renamingId', null)">Annuler</button>
                                    </form>
                                @else
                                    {!! $category->parent_id !== null ? '&nbsp;&nbsp;&nbsp;&nbsp;↳ ' : '' !!}{{ $category->name }}
                                    @if ($category->isArchived()) <span class="unknown">(archivée)</span> @endif
                                @endif
                            </td>
                            <td>{{ $category->isCommon() ? 'Commune' : 'Privée' }}</td>
                            <td class="actions">
                                @if ($category->isArchived())
                                    <button type="button" class="link" wire:click="bringBack('{{ $category->id }}')">Remettre en service</button>
                                @else
                                    <button type="button" class="link" wire:click="startRenaming('{{ $category->id }}')">Renommer</button>
                                    <button type="button" class="link danger" wire:click="archive('{{ $category->id }}')" wire:confirm="Archiver « {{ $category->name }} »{{ $category->parent_id === null ? ' et ses sous-catégories' : '' }} ? Les opérations qui la portent la gardent.">Archiver</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="3">Aucune catégorie.</td></tr>
                @endforelse
            </tbody>
        </x-table>
    @endforeach
</div>
