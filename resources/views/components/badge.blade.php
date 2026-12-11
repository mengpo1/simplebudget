@props(['type' => null])
{{-- A state in a word: the word says it, the colour only helps (« success », « warning », or none). --}}
<span {{ $attributes->class(['badge', $type]) }}>{{ $slot }}</span>
