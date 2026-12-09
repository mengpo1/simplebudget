@props(['type' => 'success'])
{{-- A message of the page, said by a pictogram and by words, never by a colour alone. "success": what the form of
     the previous page has done, announced when the reader is free. "info": what the page points out. "warning":
     what must be read before going on. "error": what cannot be done. The last three say themselves, by a role
     given here or on their own sentence, how they are announced. --}}
<div {{ $attributes->class(['msg', $type]) }} @if ($type === 'success') role="status" @endif>
    <x-icon :name="['success' => 'check', 'info' => 'info', 'warning' => 'triangle-alert', 'error' => 'triangle-alert'][$type]" />
    <div>{{ $slot }}</div>
</div>
