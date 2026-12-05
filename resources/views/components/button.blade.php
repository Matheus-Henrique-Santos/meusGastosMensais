@props([
    'variant' => 'primary',
    'href' => null,
    'type' => 'button',
])

@php
    $base = 'inline-flex items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-4 disabled:cursor-not-allowed disabled:opacity-60';

    $variants = [
        'primary' => 'bg-brand-600 text-white shadow-sm hover:bg-brand-700 focus-visible:ring-brand-200',
        'secondary' => 'border border-ink-200 bg-white text-ink-800 hover:bg-ink-50 focus-visible:ring-ink-200',
        'danger' => 'bg-expense-600 text-white shadow-sm hover:bg-expense-700 focus-visible:ring-expense-100',
        'ghost' => 'text-ink-600 hover:bg-ink-100 hover:text-ink-900 focus-visible:ring-ink-200',
    ];

    $classes = $base.' '.($variants[$variant] ?? $variants['primary']);
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->class($classes) }}>{{ $slot }}</button>
@endif
