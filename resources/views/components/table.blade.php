@props(['label'])
{{-- A table that keeps its columns and their headings at every width: when it is wider than its frame, the frame
     scrolls and never the page. The frame carries the name of the table and is reached from the keyboard. --}}
<div class="scroll" role="region" aria-label="{{ $label }}" tabindex="0">
    <table {{ $attributes }}>
        <caption class="sr">{{ $label }}</caption>
        {{ $slot }}
    </table>
</div>
