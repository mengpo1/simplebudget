@props(['title' => null])
{{-- A framed part of a page, with its heading when it has one. --}}
<section {{ $attributes->class('card') }}>
    @if ($title)
        <h2>{{ $title }}</h2>
    @endif
    {{ $slot }}
</section>
