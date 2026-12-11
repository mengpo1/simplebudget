@props(['route', 'icon', 'within' => []])
{{-- An entry of the navigation: the page shown is announced as the current one, never by its colour alone. --}}
<a href="{{ route($route) }}"@if (request()->routeIs($route, ...$within)) aria-current="page"@endif {{ $attributes }}><x-icon :name="$icon" />{{ $slot }}</a>
