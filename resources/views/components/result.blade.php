@props(['message' => null, 'error' => null, 'href' => null, 'more' => null])
{{-- The result of an action on a Livewire page, shown where the reader is: the region stays in the window
     wherever in the page the action was taken (DESIGN.md §5.2, §7.2). Its two zones are always there, even
     empty, so that what comes into them is announced: a refusal interrupts, a success is said when the reader
     is free. They stand side by side: an alert inside a status would be said twice. A success that is more
     than a sentence is given as the content of the component, and stays until the next action. --}}
<div class="result">
    <div role="alert">
        @if ($error)
            <p class="msg error"><x-icon name="triangle-alert" /><span>{{ $error }}</span></p>
        @endif
    </div>
    <div role="status">
        @if ($message)
            <p class="msg success">
                {{-- What a success changed elsewhere is one link away: the lines a choice of category changed (DESIGN.md §4.2). --}}
                <x-icon name="check" /><span>{{ $message }}@if ($href !== null) <a href="{{ $href }}">{{ $more }}</a>@endif</span>
                <button type="button" class="icon-btn" wire:click="$set('notice', '')" aria-label="Fermer ce message"><x-icon name="x" /></button>
            </p>
        @elseif ($slot->hasActualContent())
            <div class="msg success"><x-icon name="check" /><div>{{ $slot }}</div></div>
        @endif
    </div>
</div>
