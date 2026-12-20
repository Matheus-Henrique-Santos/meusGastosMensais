@props(['flows'])

{{-- Paid income × expenses per month as grouped bars, drawn on the server. The table
     below carries the same numbers for screen readers. --}}
@php
    $width = 640;
    $height = 200;
    $base = 172;
    $max = max(1, ...array_map(fn ($flow) => max($flow->income, $flow->expenses), $flows));
    $group = $width / count($flows);
    $bar = min(28, $group * 0.28);
    // A month with more refunds than purchases has negative expenses: no bar, the table has the number.
    $scale = fn (int $cents) => round(max(0, $cents) / $max * ($base - 8), 1);
@endphp

<figure {{ $attributes }}>
    <svg viewBox="0 0 {{ $width }} {{ $height }}" class="h-auto w-full" role="img" aria-labelledby="cash-flow-title">
        <title id="cash-flow-title">Receitas e despesas pagas nos últimos {{ count($flows) }} meses</title>
        <line x1="0" x2="{{ $width }}" y1="{{ $base }}" y2="{{ $base }}" class="stroke-ink-200" stroke-width="1" />
        @foreach ($flows as $index => $flow)
            @php($center = $group * $index + $group / 2)
            <rect x="{{ round($center - $bar - 2, 1) }}" y="{{ $base - $scale($flow->income) }}" width="{{ $bar }}" height="{{ $scale($flow->income) }}" rx="5" class="fill-income-500" />
            <rect x="{{ round($center + 2, 1) }}" y="{{ $base - $scale($flow->expenses) }}" width="{{ $bar }}" height="{{ $scale($flow->expenses) }}" rx="5" class="fill-expense-500" />
            <text x="{{ round($center, 1) }}" y="{{ $height - 6 }}" text-anchor="middle" class="fill-ink-500 text-[13px]">{{ $flow->month->locale('pt_BR')->translatedFormat('M') }}</text>
        @endforeach
    </svg>
    <figcaption class="mt-3 flex gap-4 text-xs text-ink-500">
        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-income-500"></span>Receitas</span>
        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-expense-500"></span>Despesas</span>
    </figcaption>
    <table class="sr-only">
        <caption>Fluxo de caixa por mês</caption>
        <thead><tr><th scope="col">Mês</th><th scope="col">Receitas</th><th scope="col">Despesas</th></tr></thead>
        <tbody>
            @foreach ($flows as $flow)
                <tr>
                    <th scope="row">{{ $flow->month->locale('pt_BR')->translatedFormat('F/Y') }}</th>
                    <td>{{ \App\Support\Money::fromCents($flow->income)->format() }}</td>
                    <td>{{ \App\Support\Money::fromCents($flow->expenses)->format() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</figure>
