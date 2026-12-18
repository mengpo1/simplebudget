@props(['id', 'name', 'label' => 'Autres actions'])
{{-- A row's less frequent actions behind one button (UX-08 reception, REC-007): a list that opens by HTML alone — a
     popover, no script —, under its button where the browser anchors it. The button shows a pictogram and a word;
     its name says what row it acts on. Each action keeps its own pictogram and words, and closes the list once
     chosen (popovertargetaction="hide" on each, written by the page). What is done most often stays out of it. --}}
<div {{ $attributes->class('more-actions') }}>
    <button type="button" class="secondary more-btn" popovertarget="{{ $id }}" aria-label="{{ $label }} : {{ $name }}"><x-icon name="ellipsis" />{{ $label }}</button>
    <div id="{{ $id }}" popover class="actions-pop">{{ $slot }}</div>
</div>
