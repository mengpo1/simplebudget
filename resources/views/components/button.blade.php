@props(['href' => null, 'type' => 'button'])
{{-- An action. With an address it is a link that looks the same: a link goes somewhere, a button does something.
     The classes of the stylesheet (« secondary », « danger ») are given as for any button. --}}
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class(['btn']) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes }}>{{ $slot }}</button>
@endif
