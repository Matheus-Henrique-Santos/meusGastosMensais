@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
])

@php($invalid = $errors->has($name))

<div>
    <label for="{{ $name }}" class="field-label">{{ $label }}</label>
    <input
        id="{{ $name }}"
        name="{{ $name }}"
        type="{{ $type }}"
        @if ($type !== 'password') value="{{ old($name, $value) }}" @endif
        @if ($invalid) aria-invalid="true" aria-describedby="{{ $name }}-error" @endif
        {{ $attributes->class('field-input') }}
    >
    @error($name)
        <p id="{{ $name }}-error" class="field-error">{{ $message }}</p>
    @enderror
</div>
