@props(['label', 'name', 'id' => null, 'type' => 'text', 'hint' => null, 'error' => null])
{{-- A field of a form sent by the browser: its label, its help and what was refused, each tied to the field so
     that they are read with it. The refusal is the one of the field's name unless another is given. --}}
@php
    $id ??= $name;
    $error ??= isset($errors) ? $errors->first($name) : null;
    $described = trim(($hint ? $id.'-aide ' : '').($error ? $id.'-erreur' : ''));
@endphp
<div class="field">
    <label for="{{ $id }}">{{ $label }}</label>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}"@if ($described) aria-describedby="{{ $described }}"@endif @if ($error) aria-invalid="true"@endif {{ $attributes }}>
    @if ($hint)
        <p class="hint" id="{{ $id }}-aide">{{ $hint }}</p>
    @endif
    @if ($error)
        <p class="error" id="{{ $id }}-erreur" role="alert">{{ $error }}</p>
    @endif
</div>
