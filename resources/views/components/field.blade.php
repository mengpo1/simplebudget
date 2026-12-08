@props(['label', 'name', 'type' => 'text', 'error' => null])
{{-- A field of a form sent by the browser: its label and what was refused, tied to the field so that they are
     read with it. The refusal is the one of the field's name unless another is given. --}}
@php($error ??= isset($errors) ? $errors->first($name) : null)
<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}"@if ($error) aria-describedby="{{ $name }}-erreur" aria-invalid="true"@endif {{ $attributes }}>
    @if ($error)
        <p class="error" id="{{ $name }}-erreur" role="alert">{{ $error }}</p>
    @endif
</div>
