{{--
    One category on the page of the categories: its name, how it is shared and its state, each said by a badge, and
    what can be done with it — or, while it is being renamed, the field that renames it, with its refusal under it.
    Included by livewire/categories with $category, for a category and for each of its sub-categories.
--}}
<div class="entry">
    @if ($renamingId === $category->id)
        <form wire:submit="rename">
            <input type="text" wire:model="newName" maxlength="80" aria-label="Nouveau nom de « {{ $category->name }} »" required
                @error('newName') aria-invalid="true" aria-describedby="category-rename-error" @enderror>
            <button type="submit">Renommer</button>
            <button type="button" class="secondary" wire:click="$set('renamingId', null)">Annuler</button>
            @error('newName') <p class="error" id="category-rename-error" role="alert">{{ $message }}</p> @enderror
        </form>
    @else
        <span class="name">{{ $category->name }}</span>
        <span class="marks">
            <x-badge>{{ $category->isCommon() ? 'Commune' : 'Privée' }}</x-badge>
            @if ($category->isArchived()) <x-badge>Archivée</x-badge> @endif
        </span>
        {{-- Each action names its category: read out of the list, « Renommer » alone would say nothing. --}}
        <span class="actions">
            @if ($category->isArchived())
                <button type="button" class="link" wire:click="bringBack('{{ $category->id }}')" aria-label="Remettre en service « {{ $category->name }} »">Remettre en service</button>
            @else
                <button type="button" class="link" wire:click="startRenaming('{{ $category->id }}')" aria-label="Renommer « {{ $category->name }} »">Renommer</button>
                <button type="button" class="link" wire:click="archive('{{ $category->id }}')" aria-label="Archiver « {{ $category->name }} »" wire:confirm="Archiver « {{ $category->name }} »{{ $category->parent_id === null ? ' et ses sous-catégories' : '' }} ? Les opérations qui la portent la gardent.">Archiver</button>
            @endif
        </span>
    @endif
</div>
