@props(['points'])

{{-- Balance at the end of each day as a line with a soft area under it. --}}
@php
    $width = 640;
    $height = 160;
    $pad = 10;
    $values = array_map(fn ($point) => $point->balance->cents, $points);
    [$min, $max] = [min($values), max($values)];
    $range = max(1, $max - $min);
    $step = ($width - 2 * $pad) / max(1, count($points) - 1);
    $y = fn (int $cents) => $max === $min ? $height / 2 : round($pad + ($max - $cents) / $range * ($height - 2 * $pad), 1);
    $coords = array_map(fn ($cents, $index) => round($pad + $index * $step, 1).' '.$y($cents), $values, array_keys($values));
    $line = 'M'.implode(' L', $coords);
    $area = $line.' L'.round($pad + (count($points) - 1) * $step, 1).' '.$height.' L'.$pad.' '.$height.' Z';
    $first = $points[0];
    $last = $points[count($points) - 1];
@endphp

<figure {{ $attributes }}>
    <svg viewBox="0 0 {{ $width }} {{ $height }}" class="h-auto w-full" role="img" aria-labelledby="trend-title" preserveAspectRatio="none">
        <title id="trend-title">Saldo de {{ $first->balance->format() }} em {{ $first->day->format('d/m') }} para {{ $last->balance->format() }} em {{ $last->day->format('d/m') }}</title>
        <path d="{{ $area }}" class="fill-brand-100/70" />
        <path d="{{ $line }}" fill="none" class="stroke-brand-600" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
        <circle cx="{{ round($pad + (count($points) - 1) * $step, 1) }}" cy="{{ $y($last->balance->cents) }}" r="4.5" class="fill-brand-600" />
    </svg>
    <figcaption class="mt-2 flex justify-between text-xs text-ink-500 tabular-nums">
        <span>{{ $first->day->format('d/m') }}</span>
        <span>mín. {{ \App\Support\Money::fromCents($min)->format() }} · máx. {{ \App\Support\Money::fromCents($max)->format() }}</span>
        <span>hoje</span>
    </figcaption>
</figure>
