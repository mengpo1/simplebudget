@props(['label', 'id' => null])
{{-- An explanation behind an « ⓘ » (UX-08 reception, REC-004): a button that opens a popover by HTML alone — no
     script. A click, a touch, Enter or Space opens it and closes it; Escape or a click elsewhere closes it. The
     button is named after what it explains and tells whether its text is open; once open, the text follows it in the
     page, where a screen reader reads it.
     Only what explains goes here: an amount, a state or a warning stays on the page. The text is phrasing content
     (words, links, emphasis). Two explanations of the same name and text on one page need their own ids. --}}
@php($id ??= 'info-'.substr(md5($label.'|'.$slot), 0, 12))
<span {{ $attributes->class('info') }}><button type="button" class="info-btn" popovertarget="{{ $id }}" aria-label="Explication : {{ $label }}"><x-icon name="info" /></button><span id="{{ $id }}" popover class="info-pop">{{ $slot }}</span></span>
