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

            <main class="mx-auto max-w-6xl px-4 py-8 sm:px-8">
                @if (session('status'))
                    <div role="status" class="mb-6 rounded-xl border border-income-100 bg-income-50 px-4 py-3 text-sm font-medium text-income-700">
                        {{ session('status') }}
                    </div>
                @endif

                {{ $slot }}
            </main>
        </div>
    </div>
</body>
</html>
