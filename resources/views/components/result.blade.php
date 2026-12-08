@props(['message' => null, 'error' => null])
{{-- The result of an action on a Livewire page, shown where the reader is: the region stays in the window
     wherever in the page the action was taken (DESIGN.md §5.2, §7.2). It is always there, even empty, so that
     what comes into it is announced. A refusal interrupts; a success is said when the reader is free. --}}
<div class="result" role="status">
    @if ($error)
        <p class="msg error" role="alert"><x-icon name="triangle-alert" /><span>{{ $error }}</span></p>
    @endif
    @if ($message)
        <p class="msg success">
            <x-icon name="check" /><span>{{ $message }}</span>
            <button type="button" class="icon-btn" wire:click="$set('notice', '')" aria-label="Fermer ce message"><x-icon name="x" /></button>
        </p>
    @endif
</div>
