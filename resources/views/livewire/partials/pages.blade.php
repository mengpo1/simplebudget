<p class="pages">
    {{ $pages->total() }} {{ $what }} · page {{ $pages->currentPage() }} sur {{ $pages->lastPage() }}
    @if (! $pages->onFirstPage())
        <button type="button" class="link" wire:click="previousPage">Page précédente</button>
    @endif
    @if ($pages->hasMorePages())
        <button type="button" class="link" wire:click="nextPage">Page suivante</button>
    @endif
</p>
