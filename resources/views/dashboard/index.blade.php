<x-layouts.app title="Visão geral">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-ink-500 first-letter:uppercase">{{ $month }}</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-ink-900">Olá, {{ str($user->name)->before(' ') }}</h1>
        </div>
    </div>

    <section class="card mt-8 flex flex-col items-center px-6 py-14 text-center">
        <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 7h18v10a2 2 0 01-2 2H5a2 2 0 01-2-2V7zm0 0l2-3h14l2 3M16 13h2" />
            </svg>
        </span>
        <h2 class="mt-5 text-lg font-semibold text-ink-900">Seu painel está pronto</h2>
        <p class="mt-2 max-w-md text-sm text-ink-500">
            Assim que você cadastrar contas e lançamentos, aqui aparecem o saldo do mês, as receitas, as despesas e os gastos por categoria.
        </p>
    </section>
</x-layouts.app>
