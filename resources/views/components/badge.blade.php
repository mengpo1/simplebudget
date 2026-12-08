@props(['type' => null])
{{-- A state in a word: the word says it, the colour only helps (« info », « success », « warning », « error »). --}}
<span {{ $attributes->class(['badge', $type]) }}>{{ $slot }}</span>
