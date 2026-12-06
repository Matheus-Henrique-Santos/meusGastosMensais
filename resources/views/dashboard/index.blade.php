<x-layouts.app title="Visão geral">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-ink-500 first-letter:uppercase">{{ $month }}</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-ink-900">Olá, {{ str($user->name)->before(' ') }}</h1>
        </div>
        @unless ($overview->isEmpty())
            <x-button :href="route('transactions.index')">Ver lançamentos</x-button>
        @endunless
    </div>

    @if ($overview->isEmpty())
        <section class="card mt-8 flex flex-col items-center px-6 py-14 text-center">
            <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 7h18v10a2 2 0 01-2 2H5a2 2 0 01-2-2V7zm0 0l2-3h14l2 3M16 13h2" />
                </svg>
            </span>
            <h2 class="mt-5 text-lg font-semibold text-ink-900">Seu painel está pronto</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">
                Assim que você cadastrar contas e lançamentos, aqui aparecem o saldo, as receitas, as despesas e os gastos por categoria.
            </p>
            <x-button :href="route('accounts.index')" class="mt-6">Cadastrar a primeira conta</x-button>
        </section>
    @else
        <section class="mt-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Resumo">
            @foreach ([
                ['Saldo em contas', $overview->balance, $overview->balance->isNegative() ? 'text-expense-600' : 'text-ink-900', $overview->accountsCount.' '.($overview->accountsCount === 1 ? 'conta' : 'contas').', sem cartões'],
                ['Receitas do mês', $overview->income, 'text-income-600', 'Só o que já entrou'],
                ['Despesas do mês', $overview->expenses, 'text-expense-600', 'Inclui compras no cartão'],
                ['Resultado do mês', $overview->result(), $overview->result()->isNegative() ? 'text-expense-600' : 'text-income-600', 'Receitas menos despesas'],
            ] as [$label, $value, $tone, $hint])
                <div class="card p-5">
                    <p class="text-sm font-medium text-ink-500">{{ $label }}</p>
                    <p class="mt-2 text-2xl font-semibold tracking-tight tabular-nums {{ $tone }}">{{ $value->format() }}</p>
                    <p class="mt-1 text-xs text-ink-500">{{ $hint }}</p>
                </div>
            @endforeach
        </section>

        <div class="mt-4 grid gap-4 xl:grid-cols-3">
            <section class="card p-5 xl:col-span-2">
                <h2 class="font-semibold text-ink-900">Fluxo de caixa</h2>
                <p class="text-sm text-ink-500">Receitas e despesas pagas, mês a mês</p>
                <x-chart.cash-flow :flows="$overview->cashFlow" class="mt-4" />
            </section>

            <section class="card p-5">
                <h2 class="font-semibold text-ink-900">Gastos por categoria</h2>
                <p class="text-sm text-ink-500">Despesas pagas deste mês</p>
                @if ($overview->spending === [])
                    <p class="mt-8 text-center text-sm text-ink-500">Nenhuma despesa paga neste mês ainda.</p>
                @else
                    <ul class="mt-4 space-y-3">
                        @foreach ($overview->spending as $line)
                            <li>
                                <div class="flex items-baseline justify-between gap-3 text-sm">
                                    <span class="truncate font-medium text-ink-800">{{ $line->name }}</span>
                                    <span class="shrink-0 tabular-nums text-ink-600">{{ $line->spent->format() }} <span class="text-ink-500">· {{ number_format($line->share * 100, 0) }}%</span></span>
                                </div>
                                <div class="mt-1.5 h-2 rounded-full bg-ink-100" aria-hidden="true">
                                    <div class="h-2 rounded-full bg-expense-500" style="width: {{ max(2, round($line->share * 100, 1)) }}%"></div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="card p-5 xl:col-span-2">
                <h2 class="font-semibold text-ink-900">Evolução do saldo</h2>
                <p class="text-sm text-ink-500">Últimos {{ count($overview->trend) }} dias, contas sem cartões</p>
                <x-chart.balance-trend :points="$overview->trend" class="mt-4" />
            </section>

            <section class="card p-5">
                <h2 class="font-semibold text-ink-900">A pagar e a receber</h2>
                <p class="text-sm text-ink-500">Pendentes até {{ now()->addDays(\App\Finance\Dashboard\DashboardReport::UPCOMING_DAYS)->format('d/m') }}</p>
                @if ($overview->upcoming->isEmpty())
                    <p class="mt-8 text-center text-sm text-ink-500">Nada pendente para os próximos dias.</p>
                @else
                    <ul class="mt-4 divide-y divide-ink-100">
                        @foreach ($overview->upcoming as $entry)
                            @php($overdue = $entry->occurred_on->lt(today()))
                            <li class="flex items-center gap-3 py-2.5">
                                <span @class([
                                    'grid w-12 shrink-0 place-items-center rounded-xl py-1 text-xs font-semibold tabular-nums',
                                    'bg-expense-50 text-expense-700' => $overdue,
                                    'bg-pending-50 text-pending-700' => ! $overdue,
                                ])>{{ $entry->occurred_on->format('d/m') }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-ink-900">{{ $entry->description }}</p>
                                    <p class="truncate text-xs text-ink-500">{{ $entry->account->name }}{{ $overdue ? ' · atrasado' : '' }}</p>
                                </div>
                                <span @class(['shrink-0 text-sm font-semibold tabular-nums', 'text-expense-600' => $entry->amount->isNegative(), 'text-income-600' => ! $entry->amount->isNegative()])>{{ $entry->amount->format() }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    @endif
</x-layouts.app>
