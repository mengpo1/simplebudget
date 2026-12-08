{{-- What the form of the previous page has done, said on the page that follows: a pictogram and words say it,
     never a colour alone, and it is announced when the reader is free. --}}
<div {{ $attributes->class(['msg', 'success']) }} role="status">
    <x-icon name="check" />
    <div>{{ $slot }}</div>
</div>
