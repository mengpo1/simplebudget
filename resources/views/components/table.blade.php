@props(['label'])
{{-- A table that never makes the page scroll sideways and never leaves a value without the heading of its column.
     From 720 px it keeps its columns: wider than its frame, it scrolls inside it, and the frame carries its name and is
     reached from the keyboard. Below, the stylesheet turns each row into a pile and writes before each cell the
     heading of its column: the headings are read here, in the table as it is written, and handed over as --c1, --c2…
     No cell is rewritten. The headings are one row of plain cells: a second row, or a heading across several
     columns, would be numbered wrongly. --}}
@php
    // Its own row of headings opens the table: the one of a table written inside a cell is not taken for it.
    preg_match('/^<thead\b.*?<\/thead>/s', ltrim($slot), $head);
    preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $head[0] ?? '', $cells);
    // Every column says its heading or says it has none: a table inside a cell never borrows one from the table around.
    $headings = collect($cells[1])
        ->map(fn ($cell) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5))))
        ->map(fn ($text, $index) => '--c'.($index + 1).': '.($text === '' ? 'none' : '"'.addcslashes($text, '"\\').'"').';')
        ->implode(' ');
@endphp
<div class="scroll" role="region" aria-label="{{ $label }}" tabindex="0">
    <table {{ $headings === '' ? $attributes : $attributes->class('labelled')->merge(['style' => $headings]) }}>
        <caption class="sr">{{ $label }}</caption>
        {{ $slot }}
    </table>
</div>
