@php
    $fields = [
        'principal' => ['Valor do empréstimo', 'text', 'decimal', 'Ex.: 10.000,00'],
        'term' => ['Prazo (meses)', 'text', 'numeric', 'Ex.: 24'],
        'rate' => ['Juros ao mês (%)', 'text', 'decimal', 'Ex.: 1,99'],
        'firstDueDate' => ['1º vencimento', 'date', null, null],
    ];
@endphp

<div>
    <x-page-header title="Simular empréstimo" description="Quanto fica cada parcela, quanto você paga no total e quanto da sua renda isso compromete." />

    <x-flash :status="$notice" :error="$problem" />

    <div class="grid gap-6 xl:grid-cols-[22rem_1fr]">
        <section class="card p-5" aria-labelledby="loan-form-title">
            <h2 id="loan-form-title" class="font-semibold text-ink-900">Dados do empréstimo</h2>

            <form wire:submit="simulate" class="mt-4 space-y-4" novalidate>
                @foreach ($fields as $name => [$label, $type, $inputmode, $placeholder])
                    <div>
                        <label for="loan-{{ $name }}" class="field-label">{{ $label }}</label>
                        <input id="loan-{{ $name }}" type="{{ $type }}" wire:model="{{ $name }}" class="field-input tabular-nums"
                               @if ($inputmode) inputmode="{{ $inputmode }}" @endif
                               @if ($placeholder) placeholder="{{ $placeholder }}" @endif
                               @invalid($name)>
                        @error($name) <p id="{{ \App\Support\FieldError::id($name) }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endforeach

                <fieldset>
                    <legend class="field-label">Sistema de amortização</legend>
                    <div class="mt-1 space-y-2">
                        @foreach ($methods as $option)
                            <label class="flex items-center gap-2 text-sm text-ink-700">
                                <input type="radio" name="method" value="{{ $option->value }}" wire:model="method" class="text-brand-600 focus:ring-brand-500">
                                {{ $option->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('method') <p id="{{ \App\Support\FieldError::id('method') }}" class="field-error">{{ $message }}</p> @enderror
                </fieldset>

                <div>
                    <label for="loan-income" class="field-label">Renda mensal</label>
                    <input id="loan-income" type="text" inputmode="decimal" wire:model="income" class="field-input tabular-nums" placeholder="Opcional"
                           @invalid('income')>
                    <p class="mt-1 text-xs text-ink-500">Começa pela média das suas receitas dos últimos 3 meses. Some a renda de quem divide as contas com você, se for o caso.</p>
                    @error('income') <p id="{{ \App\Support\FieldError::id('income') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <x-button type="submit" class="w-full" wire:loading.attr="disabled" wire:target="simulate">Simular</x-button>
            </form>
        </section>

        <section aria-live="polite" aria-labelledby="loan-result-title">
            <h2 id="loan-result-title" class="sr-only">Resultado</h2>

            @if ($result === null)
                <div class="card flex flex-col items-center px-6 py-14 text-center">
                    <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 7h6m-6 4h6m-6 4h3M6 3h12a1 1 0 011 1v16a1 1 0 01-1 1H6a1 1 0 01-1-1V4a1 1 0 011-1z" /></svg>
                    </span>
                    <p class="mt-4 max-w-md text-sm text-ink-500">Preencha valor, prazo e juros para ver as parcelas. Nada é salvo: é só uma conta para decidir com calma.</p>
                </div>
            @else
                @php($commitment = $result['commitment'])

                @if ($commitment !== null && $commitment > $limit)
                    <div role="alert" class="mb-4 rounded-xl border border-expense-100 bg-expense-50 px-4 py-3 text-sm text-expense-700">
                        A maior parcela ({{ $result['largest'] }}) leva <strong>{{ number_format($commitment * 100, 1, ',', '.') }}%</strong> da sua renda mensal, acima de {{ (int) ($limit * 100) }}%. Bancos costumam recusar ou pedir garantia acima disso, e sobra pouco para imprevistos.
                    </div>
                @endif

                @if ($result['fellBack'])
                    <p class="mb-4 rounded-xl border border-ink-200 bg-ink-50 px-4 py-3 text-sm text-ink-700">O serviço de crédito não respondeu: estas parcelas foram calculadas aqui, sem IOF e sem CET.</p>
                @elseif (! $result['fromService'])
                    <p class="mb-4 rounded-xl border border-ink-200 bg-ink-50 px-4 py-3 text-sm text-ink-700">Cálculo sem IOF e sem CET (custo efetivo total): o valor real das parcelas no banco tende a ser um pouco maior.</p>
                @endif

                <dl class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <div class="card p-4">
                        <dt class="text-sm text-ink-500">{{ $result['first'] === $result['last'] ? 'Parcela' : '1ª parcela' }}</dt>
                        <dd class="mt-1 text-xl font-semibold text-ink-900 tabular-nums">{{ $result['first'] }}</dd>
                        @if ($result['first'] !== $result['last'])
                            <dd class="text-xs text-ink-500 tabular-nums">última {{ $result['last'] }}</dd>
                        @endif
                    </div>
                    <div class="card p-4">
                        <dt class="text-sm text-ink-500">Total pago</dt>
                        <dd class="mt-1 text-xl font-semibold text-ink-900 tabular-nums">{{ $result['total'] }}</dd>
                        <dd class="text-xs text-ink-500 tabular-nums">juros {{ $result['interest'] }}</dd>
                    </div>
                    <div class="card p-4">
                        <dt class="text-sm text-ink-500">Renda comprometida</dt>
                        @if ($commitment === null)
                            <dd class="mt-1 text-sm text-ink-500">Informe a renda mensal para ver.</dd>
                        @else
                            <dd @class(['mt-1 text-xl font-semibold tabular-nums', 'text-expense-700' => $commitment > $limit, 'text-income-700' => $commitment <= $limit])>{{ number_format($commitment * 100, 1, ',', '.') }}%</dd>
                            <dd class="text-xs text-ink-500">com a maior parcela</dd>
                        @endif
                    </div>
                    <div class="card p-4">
                        <dt class="text-sm text-ink-500">CET</dt>
                        @if ($result['cetMonthly'] !== null)
                            <dd class="mt-1 text-xl font-semibold text-ink-900 tabular-nums">{{ $result['cetMonthly'] }} a.m.</dd>
                            <dd class="text-xs text-ink-500 tabular-nums">{{ $result['cetYearly'] }} a.a.</dd>
                        @else
                            <dd class="mt-1 text-sm text-ink-500">Só com o serviço de crédito.</dd>
                        @endif
                    </div>
                </dl>

                @if ($result['iof'] !== null)
                    <p class="mt-4 text-sm text-ink-600">
                        IOF de <span class="tabular-nums">{{ $result['iof'] }}</span> incluído nas parcelas: valor financiado <span class="tabular-nums">{{ $result['financed'] }}</span>, você recebe <span class="tabular-nums">{{ $result['released'] }}</span>.
                    </p>
                @endif

                <div class="card mt-4 overflow-x-auto">
                    <table class="w-full min-w-[36rem] text-sm">
                        <caption class="px-4 pt-4 text-left font-semibold text-ink-900">Parcelas · {{ $result['method'] }}</caption>
                        <thead>
                            <tr class="border-b border-ink-100 text-left text-xs uppercase tracking-wide text-ink-500">
                                <th scope="col" class="px-4 py-2">Nº</th>
                                <th scope="col" class="px-4 py-2">Vencimento</th>
                                <th scope="col" class="px-4 py-2 text-right">Parcela</th>
                                <th scope="col" class="px-4 py-2 text-right">Juros</th>
                                <th scope="col" class="px-4 py-2 text-right">Amortização</th>
                                <th scope="col" class="px-4 py-2 text-right">Saldo</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            @foreach ($result['installments'] as [$number, $due, $payment, $interest, $amortization, $balance])
                                <tr wire:key="installment-{{ $number }}" class="border-b border-ink-50 last:border-0">
                                    <td class="px-4 py-2 text-ink-500">{{ $number }}</td>
                                    <td class="px-4 py-2">{{ $due }}</td>
                                    <td class="px-4 py-2 text-right font-medium text-ink-900">{{ $payment }}</td>
                                    <td class="px-4 py-2 text-right">{{ $interest }}</td>
                                    <td class="px-4 py-2 text-right">{{ $amortization }}</td>
                                    <td class="px-4 py-2 text-right">{{ $balance }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</div>
