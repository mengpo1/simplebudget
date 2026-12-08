@props(['variant' => 'primary', 'href' => null, 'type' => 'button'])
{{-- An action: « primary » for the one a screen is there for, « secondary » for the others, « danger » for what
     removes. With an address it is a link that looks the same: a link goes somewhere, a button does something. --}}
@php($look = $variant === 'primary' ? [] : [$variant])
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class(['btn', ...$look]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $look ? $attributes->class($look) : $attributes }}>{{ $slot }}</button>
@endif
