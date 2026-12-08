@props(['type' => 'info'])
{{-- A message: its pictogram and its words say what it is, never its colour alone. An error or a warning
     interrupts (alert); the rest is announced when the reader is free (status). --}}
@php($urgent = in_array($type, ['error', 'warning'], true))
<div {{ $attributes->class(['msg', $type]) }} role="{{ $urgent ? 'alert' : 'status' }}">
    <x-icon :name="['success' => 'check', 'warning' => 'triangle-alert', 'error' => 'triangle-alert'][$type] ?? 'info'" />
    <div>{{ $slot }}</div>
</div>
