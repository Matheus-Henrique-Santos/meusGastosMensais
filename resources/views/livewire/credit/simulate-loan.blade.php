@php
    $fields = [
        'principal' => ['Valor do empréstimo', 'text', 'decimal', 'Ex.: 10.000,00', []],
        'term' => ['Prazo (meses)', 'text', 'numeric', 'Ex.: 24', []],
        'rate' => ['Juros ao mês (%)', 'text', 'decimal', 'Ex.: 1,99', []],
        'firstDueDate' => ['1º vencimento', 'date', null, null, ['min' => $minDue, 'max' => $maxDue]],
    ];
@endphp

<div>
    <x-page-header title="Simular empréstimo" description="Quanto fica cada parcela, quanto você paga no total e quanto da sua renda isso compromete." />

    <x-flash :status="$notice" :error="$problem" />

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-[22rem_minmax(0,1fr)]">
        <section class="card p-5" aria-labelledby="loan-form-title">
            <h2 id="loan-form-title" class="font-semibold text-ink-900">Dados do empréstimo</h2>

            <form wire:submit="simulate" class="mt-4 space-y-4" novalidate>
                @foreach ($fields as $name => [$label, $type, $inputmode, $placeholder, $extra])
                    <div>
                        <label for="loan-{{ $name }}" class="field-label">{{ $label }}</label>
                        <input id="loan-{{ $name }}" type="{{ $type }}" wire:model="{{ $name }}" class="field-input tabular-nums"
                               @if ($inputmode) inputmode="{{ $inputmode }}" @endif
                               @if ($placeholder) placeholder="{{ $placeholder }}" @endif
                               @foreach ($extra as $attribute => $value) {{ $attribute }}="{{ $value }}" @endforeach
                               @invalid($name)>
                        @error($name) <p id="{{ \App\Support\FieldError::id($name) }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endforeach

                <fieldset @error('method') aria-describedby="{{ \App\Support\FieldError::id('method') }}" @enderror>
                    <legend class="field-label">Sistema de amortização</legend>
                    <div class="mt-1 space-y-2">
                        @foreach ($methods as $option)
                            <label class="flex items-center gap-2 text-sm text-ink-700">
                                <input type="radio" name="method" value="{{ $option->value }}" wire:model="method" class="size-4 accent-brand-600">
                                {{ $option->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('method') <p id="{{ \App\Support\FieldError::id('method') }}" class="field-error">{{ $message }}</p> @enderror
                </fieldset>

                <div>
                    <label for="loan-income" class="field-label">Renda mensal</label>
                    <input id="loan-income" type="text" inputmode="decimal" wire:model="income" class="field-input tabular-nums" placeholder="Opcional"
                           @invalid('income', 'loan-income-hint')>
                    <p id="loan-income-hint" class="mt-1 text-xs text-ink-500">Para ver quanto da renda a parcela compromete. Sugerimos a média das receitas recebidas nos últimos 3 meses completos; some a renda de quem divide as contas com você, se for o caso.</p>
                    @error('income') <p id="{{ \App\Support\FieldError::id('income') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <x-button type="submit" class="w-full" wire:loading.attr="disabled" wire:target="simulate">
                    <span wire:loading.remove wire:target="simulate">Simular</span>
                    <span wire:loading wire:target="simulate">Calculando…</span>
                </x-button>
            </form>
        </section>

        <section class="min-w-0 transition-opacity" aria-labelledby="loan-result-title" wire:loading.class="opacity-60" wire:loading.attr="aria-busy" wire:target="simulate">
            <h2 id="loan-result-title" class="sr-only">Resultado</h2>

            {{-- Always in the page, so screen readers announce the text when it changes. --}}
            <p role="status" class="sr-only">
                @if ($result !== null)
                    Simulação pronta: {{ $result['first'] === $result['last'] ? 'parcela de '.$result['first'] : '1ª parcela de '.$result['first'] }}, total de {{ $result['total'] }}{{ $result['commitment'] !== null ? ', '.number_format($result['commitment'], 1, ',', '.').'% da renda' : '' }}.
                @endif
            </p>

            @if ($result === null)
                <div class="card flex flex-col items-center px-6 py-14 text-center">
                    <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 7h6m-6 4h6m-6 4h3M6 3h12a1 1 0 011 1v16a1 1 0 01-1 1H6a1 1 0 01-1-1V4a1 1 0 011-1z" /></svg>
                    </span>
                    <p class="mt-4 max-w-md text-sm text-ink-500">
                        {{-- The notice repeated here: on a phone the one at the top is far from the button. --}}
                        {{ $problem ? 'Sem resultado. '.$problem : 'Preencha valor, prazo e juros para ver as parcelas. Nada é salvo: é só uma conta para decidir com calma.' }}
                    </p>
                </div>
            @else
                @php($commitment = $result['commitment'])
                @php($formatted = $commitment === null ? null : number_format($commitment, 1, ',', '.').'%')

                {{-- A new key per simulation, so x-init runs again: when the result starts below the
                     top third of the screen (the form sits above it below the xl breakpoint), bring it
                     to the top and move focus there, instead of leaving the person under the button. --}}
                <div wire:key="loan-result-{{ $runs }}" class="scroll-mt-4" x-data
                     x-init="$nextTick(() => {
                         const top = $el.getBoundingClientRect().top;
                         if (top >= 0 && top <= window.innerHeight / 3) return;
                         $el.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                         $refs.summary.focus({ preventScroll: true });
                     })">
                    {{-- The focus target on phones: a heading (reachable by heading navigation) that
                         already reads the numbers, since moving focus can cut the polite status short. --}}
                    <h3 x-ref="summary" tabindex="-1" class="mb-4 rounded-md text-sm font-medium text-ink-700 outline-none focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-500">
                        {{ $result['summary'] }} · {{ $result['method'] }}<span class="sr-only">: {{ $result['first'] === $result['last'] ? 'parcela de '.$result['first'] : '1ª parcela de '.$result['first'] }}, total de {{ $result['total'] }}{{ $commitment !== null ? ', '.$formatted.' da renda' : '' }}.</span>
                    </h3>

                    @if ($commitment !== null && $commitment > $limit)
                        <div role="alert" class="mb-4 rounded-xl border border-expense-100 bg-expense-50 px-4 py-3 text-sm text-expense-700">
                            A maior parcela ({{ $result['largest'] }}) compromete <strong>{{ $formatted }}</strong> da sua renda mensal, acima dos {{ (int) $limit }}% que muitos bancos usam como limite. E isso sem contar outras dívidas que você já tenha: sobra pouco para imprevistos.
                        </div>
                    @endif

                    @if ($result['fellBack'])
                        <p class="mb-4 rounded-xl border border-ink-200 bg-ink-50 px-4 py-3 text-sm text-ink-700">Não conseguimos calcular IOF e CET agora: mostramos a conta só com os juros.</p>
                    @elseif (! $result['fromService'])
                        <p class="mb-4 rounded-xl border border-ink-200 bg-ink-50 px-4 py-3 text-sm text-ink-700">Esta conta considera só os juros. IOF, tarifas e seguros ficam de fora, e no banco a parcela tende a sair maior: compare sempre o CET (Custo Efetivo Total) que o banco informar.</p>
                    @endif

                    <dl @class(['grid gap-4 sm:grid-cols-2', '2xl:grid-cols-4' => $result['cetMonthly'] !== null, 'xl:grid-cols-3' => $result['cetMonthly'] === null])>
                        <div class="card p-4">
                            <dt class="text-sm text-ink-500">{{ $result['first'] === $result['last'] ? 'Parcela' : '1ª parcela' }}</dt>
                            <dd class="mt-1 break-words text-xl font-semibold text-ink-900 tabular-nums">{{ $result['first'] }}</dd>
                            @if ($result['first'] !== $result['last'])
                                <dd class="text-xs text-ink-500 tabular-nums">última {{ $result['last'] }}</dd>
                            @endif
                        </div>
                        <div class="card p-4">
                            <dt class="text-sm text-ink-500">Total pago</dt>
                            <dd class="mt-1 break-words text-xl font-semibold text-ink-900 tabular-nums">{{ $result['total'] }}</dd>
                            <dd class="text-xs text-ink-500 tabular-nums">juros {{ $result['interest'] }}</dd>
                        </div>
                        <div class="card p-4">
                            <dt class="text-sm text-ink-500">Renda comprometida</dt>
                            @if ($commitment === null)
                                <dd class="mt-1 text-sm text-ink-500">Informe a renda mensal para ver.</dd>
                            @else
                                <dd @class(['mt-1 text-xl font-semibold tabular-nums', 'text-expense-700' => $commitment > $limit, 'text-income-700' => $commitment <= $limit])>{{ $formatted }}</dd>
                                <dd class="text-xs text-ink-500">com a maior parcela</dd>
                            @endif
                        </div>
                        @if ($result['cetMonthly'] !== null)
                            <div class="card p-4">
                                <dt class="text-sm text-ink-500">CET (Custo Efetivo Total)</dt>
                                <dd class="mt-1 text-xl font-semibold text-ink-900 tabular-nums">{{ $result['cetMonthly'] }} a.m.</dd>
                                <dd class="break-words text-xs text-ink-500 tabular-nums">{{ $result['cetYearly'] }} a.a.</dd>
                            </div>
                        @endif
                    </dl>

                    @if ($result['iof'] !== null)
                        <p class="mt-4 text-sm text-ink-600">
                            IOF de <span class="tabular-nums">{{ $result['iof'] }}</span> incluído nas parcelas: valor financiado <span class="tabular-nums">{{ $result['financed'] }}</span>, você recebe <span class="tabular-nums">{{ $result['released'] }}</span>.
                        </p>
                    @endif

                    {{-- On a phone the last columns are off to the right: a fade on that edge says
                         there is more, and goes away once the table is scrolled to the end. --}}
                    <div class="relative mt-4" x-data="{ more: false, check(el) { this.more = el.scrollLeft + el.clientWidth < el.scrollWidth - 4 } }">
                    <div x-ref="scroller" class="card max-h-[32rem] overflow-auto" tabindex="0" role="region" aria-labelledby="loan-installments-caption"
                         x-init="check($el)" x-on:scroll.passive="check($el)" x-on:resize.window.debounce.150ms="check($el)">
                        <table class="w-full min-w-[36rem] whitespace-nowrap text-sm">
                            <caption id="loan-installments-caption" class="px-4 pt-4 text-left font-semibold text-ink-900">Parcelas · {{ $result['method'] }}</caption>
                            {{-- The line under the header is an inset shadow on the cells: a row border stays
                                 behind when the header sticks and the rows scroll under it. --}}
                            <thead class="sticky top-0 z-10">
                                <tr class="text-left text-xs uppercase tracking-wide text-ink-500 *:bg-white *:shadow-[inset_0_-1px_0_var(--color-ink-200)]">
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
                                        <th scope="row" class="px-4 py-2 text-left font-normal text-ink-500">{{ $number }}</th>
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
                    <div x-show="more" x-transition.opacity class="pointer-events-none absolute inset-y-px right-px w-10 rounded-r-(--radius-card) bg-linear-to-l from-white" aria-hidden="true" data-scroll-hint></div>
                    </div>
                </div>
            @endif
        </section>
    </div>
</div>
