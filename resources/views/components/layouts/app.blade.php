@props(['title'])

<!DOCTYPE html>
<html lang="pt-BR" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full">
    @php
        $navigation = [
            ['label' => 'Visão geral', 'route' => 'dashboard', 'icon' => 'M3 12l9-9 9 9M5 10v10h4v-6h6v6h4V10'],
            ['label' => 'Lançamentos', 'route' => 'transactions.index', 'icon' => 'M7 7h11l-3-3m3 13H6l3 3'],
            ['label' => 'Orçamentos', 'route' => 'budgets.index', 'icon' => 'M4 19h16M7 16V9m5 7V5m5 11v-4'],
            ['label' => 'Metas', 'route' => 'goals.index', 'icon' => 'M12 21a9 9 0 100-18 9 9 0 000 18zm0-4a5 5 0 100-10 5 5 0 000 10zm0-4a1 1 0 100-2 1 1 0 000 2z'],
            ['label' => 'Simular empréstimo', 'route' => 'credit.simulator', 'icon' => 'M9 7h6m-6 4h6m-6 4h3M6 3h12a1 1 0 011 1v16a1 1 0 01-1 1H6a1 1 0 01-1-1V4a1 1 0 011-1z'],
            ['label' => 'Recorrências', 'route' => 'recurring.index', 'icon' => 'M4 12a8 8 0 0114-5.3M20 12a8 8 0 01-14 5.3M18 3v4h-4M6 21v-4h4'],
            ['label' => 'Importar extrato', 'route' => 'imports.index', 'icon' => 'M12 4v12m0 0l-4-4m4 4l4-4M4 20h16'],
            ['label' => 'Conexões', 'route' => 'banking.index', 'icon' => 'M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1 1M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1-1'],
            ['label' => 'Regras', 'route' => 'rules.index', 'icon' => 'M4 6h16M4 12h10M4 18h6m10-3l-3 3-1.5-1.5'],
            ['label' => 'Família', 'route' => 'households.index', 'icon' => 'M17 20v-1a4 4 0 00-4-4H7a4 4 0 00-4 4v1m18 0v-1a4 4 0 00-3-3.9M14 4.1a4 4 0 010 7.8M14 7a4 4 0 11-8 0 4 4 0 018 0z'],
            ['label' => 'Contas', 'route' => 'accounts.index', 'icon' => 'M3 10l9-6 9 6M5 10v8m4-8v8m6-8v8m4-8v8M3 20h18'],
            ['label' => 'Categorias', 'route' => 'categories.index', 'icon' => 'M4 6h7v7H4V6zm9 0h7v7h-7V6zM4 15h7v5H4v-5zm9 0h7v5h-7v-5z'],
            ['label' => 'Avisos', 'route' => 'profile.alerts', 'icon' => 'M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2a2 2 0 01-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9'],
            ['label' => 'Tokens de API', 'route' => 'profile.tokens', 'icon' => 'M15 7a2 2 0 012 2m4 0a6 6 0 01-7.7 5.7L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.6a1 1 0 01.3-.7l6-6A6 6 0 1121 9z'],
            ['label' => 'Trocar senha', 'route' => 'account.password.edit', 'icon' => 'M6 11h12a1 1 0 011 1v8a1 1 0 01-1 1H6a1 1 0 01-1-1v-8a1 1 0 011-1zm2 0V7a4 4 0 018 0v4m-4 4v2'],
        ];
    @endphp

    <div class="lg:grid lg:min-h-screen lg:grid-cols-[16rem_1fr]">
        <aside class="hidden border-r border-ink-200/70 bg-white px-4 py-6 lg:flex lg:flex-col">
            <a href="{{ route('dashboard') }}" class="px-2"><x-logo class="text-ink-900" /></a>

            <nav class="mt-10 flex-1 space-y-1" aria-label="Principal">
                @foreach ($navigation as $item)
                    @php($active = request()->routeIs($item['route']))
                    <a href="{{ route($item['route']) }}"
                       @if ($active) aria-current="page" @endif
                       @class([
                           'flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition',
                           'bg-brand-50 text-brand-700' => $active,
                           'text-ink-600 hover:bg-ink-50 hover:text-ink-900' => ! $active,
                       ])>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-5" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $item['icon'] }}" />
                        </svg>
                        {{ $item['label'] }}
                    </a>
                @endforeach
            </nav>

            <div class="rounded-2xl bg-ink-50 p-3">
                <p class="truncate text-sm font-semibold text-ink-900">{{ auth()->user()->name }}</p>
                <p class="truncate text-xs text-ink-500">{{ auth()->user()->email }}</p>
                <form method="POST" action="{{ route('logout') }}" class="mt-3">
                    @csrf
                    <x-button type="submit" variant="secondary" class="w-full">Sair</x-button>
                </form>
            </div>
        </aside>

        <div class="min-w-0">
            <header class="flex items-center justify-between border-b border-ink-200/70 bg-white px-4 py-3 lg:hidden">
                <a href="{{ route('dashboard') }}"><x-logo class="text-ink-900" /></a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <x-button type="submit" variant="ghost">Sair</x-button>
                </form>
            </header>
            {{-- Scrolls sideways on phones: the fade on the right hints at more items, and the current page is brought into view. --}}
            <div class="relative lg:hidden">
                <nav class="flex gap-1 overflow-x-auto border-b border-ink-200/70 bg-white py-2 pr-10 pl-4" aria-label="Principal (celular)"
                     x-data x-init="$el.querySelector('[aria-current=page]')?.scrollIntoView({ block: 'nearest', inline: 'center' })">
                    @foreach ($navigation as $item)
                        @php($active = request()->routeIs($item['route']))
                        <a href="{{ route($item['route']) }}" @if ($active) aria-current="page" @endif
                           @class([
                               'shrink-0 rounded-xl px-3 py-1.5 text-sm font-medium',
                               'bg-brand-50 text-brand-700' => $active,
                               'text-ink-600' => ! $active,
                           ])>{{ $item['label'] }}</a>
                    @endforeach
                </nav>
                <div class="pointer-events-none absolute inset-y-0 right-0 w-10 bg-linear-to-l from-white" aria-hidden="true" data-scroll-hint></div>
            </div>

            <main class="mx-auto max-w-6xl px-4 py-8 sm:px-8">
                <x-flash />

                {{ $slot }}
            </main>
        </div>
    </div>
    {{-- Shown by resources/js/session-expired.js when a Livewire action gets a 419 (session or page
         out of date). Last in the page, so it never comes before the page's own content. --}}
    <div id="session-expired" role="alert" hidden class="fixed inset-x-0 top-0 z-50 flex flex-wrap items-center justify-center gap-x-5 gap-y-3 border-b border-expense-100 bg-expense-50 px-4 py-3 text-sm text-expense-700 shadow-sm [&[hidden]]:hidden">
        <p class="max-w-prose"><strong>Esta página expirou.</strong> Ela ficou aberta por muito tempo ou o sistema foi atualizado, e a última ação não foi feita. Recarregue para continuar.</p>
        <x-button>Recarregar</x-button>
    </div>
</body>
</html>
