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
<body class="h-full">
    <div class="grid min-h-full lg:grid-cols-2">
        <aside class="relative hidden overflow-hidden bg-brand-900 p-12 text-white lg:flex lg:flex-col lg:justify-between">
            <div class="pointer-events-none absolute -top-24 -right-24 size-96 rounded-full bg-brand-600/40 blur-3xl"></div>
            <div class="pointer-events-none absolute -bottom-32 -left-16 size-96 rounded-full bg-income-500/20 blur-3xl"></div>

            <x-logo class="relative text-lg [&>span:first-child]:bg-white/15" />

            <div class="relative max-w-md">
                <p class="text-3xl leading-tight font-semibold">Saiba para onde vai cada real — sem planilha.</p>
                <ul class="mt-8 space-y-3 text-brand-100">
                    <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-income-500"></span>Contas, cartões e lançamentos num só lugar.</li>
                    <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-income-500"></span>Importe o extrato do banco e categorize automaticamente.</li>
                    <li class="flex gap-3"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-income-500"></span>Orçamento por categoria com alerta antes de estourar.</li>
                </ul>
            </div>

            <p class="relative text-sm text-brand-200">Seus dados são só seus: nada é compartilhado sem você pedir.</p>
        </aside>

        <main class="flex items-center justify-center px-4 py-12 sm:px-8">
            <div class="w-full max-w-sm">
                <x-logo class="mb-10 text-lg text-ink-900 lg:hidden" />
                {{ $slot }}
            </div>
        </main>
    </div>
</body>
</html>
