<div>
    <x-page-header :title="$account->name" :description="'Fecha todo dia '.$account->closing_day.' e vence todo dia '.$account->due_day.'.'">
        <x-slot:actions>
            <x-button variant="secondary" :href="route('accounts.index')">Contas</x-button>
            <x-button :href="route('transactions.index', ['conta' => $account->id])">Lançar compra</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    {{-- Limit --}}
    @php($usedShare = $limit->cents > 0 ? min(100, max(0, intdiv($used->cents * 100, $limit->cents))) : 0)
    <section class="card mb-6 p-5">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="text-sm font-medium text-ink-500">Limite disponível</p>
                <p @class(['mt-1 text-2xl font-semibold tabular-nums', 'text-expense-600' => $available->isNegative(), 'text-ink-900' => ! $available->isNegative()]) data-available>{{ $available->format() }}</p>
            </div>
            <p class="text-right text-sm text-ink-500">Usado <span class="font-semibold text-ink-800 tabular-nums">{{ $used->format() }}</span> de <span class="tabular-nums">{{ $limit->format() }}</span></p>
        </div>
        <div class="mt-4 h-2.5 overflow-hidden rounded-full bg-ink-100" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $usedShare }}" aria-label="Limite usado">
            <div @class(['h-full rounded-full', 'bg-brand-500' => $usedShare < 80, 'bg-pending-500' => $usedShare >= 80 && $usedShare < 100, 'bg-expense-500' => $usedShare >= 100]) style="width: {{ $usedShare }}%"></div>
        </div>
    </section>

    @if ($summaries === [])
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhuma fatura ainda</h2>
            <p class="mt-2 max-w-sm text-sm text-ink-500">Lance uma compra neste cartão (à vista ou parcelada) e ela aparece na fatura certa.</p>
        </section>
    @else
        {{-- Invoice months --}}
        <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Faturas">
            @foreach ($summaries as $summary)
                @php($key = $summary->invoice->reference_month->format('Y-m'))
                @php($status = $summary->status())
                <button type="button" wire:click="select('{{ $key }}')" wire:key="invoice-{{ $key }}"
                        @if ($key === $month) aria-current="true" @endif
                        @class([
                            'shrink-0 rounded-2xl border px-4 py-2.5 text-left transition',
                            'border-brand-600 bg-brand-600 text-white shadow-sm' => $key === $month,
                            'border-ink-200 bg-white text-ink-700 hover:border-brand-300' => $key !== $month,
                        ])>
                    <span class="block text-sm font-semibold first-letter:uppercase">{{ $summary->invoice->reference_month->locale('pt_BR')->translatedFormat('M/Y') }}</span>
                    <span class="block text-xs tabular-nums opacity-80">{{ $summary->total->format() }} · {{ $status->label() }}</span>
                </button>
            @endforeach
        </nav>

        @if ($selected)
            @php($status = $selected->status())
            <section class="card">
                <header class="flex flex-wrap items-center justify-between gap-4 border-b border-ink-100 p-5">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-lg font-semibold text-ink-900 first-letter:uppercase">Fatura de {{ $selected->invoice->reference_month->locale('pt_BR')->translatedFormat('F \d\e Y') }}</h2>
                            <span @class([
                                'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                'bg-brand-50 text-brand-700' => $status === \App\Finance\InvoiceStatus::Open,
                                'bg-pending-50 text-pending-700' => in_array($status, [\App\Finance\InvoiceStatus::Closed, \App\Finance\InvoiceStatus::AwaitingConfirmation], true),
                                'bg-income-50 text-income-700' => $status === \App\Finance\InvoiceStatus::Paid,
                                'bg-expense-50 text-expense-700' => $status === \App\Finance\InvoiceStatus::Overdue,
                            ]) data-status>{{ $status->label() }}</span>
                        </div>
                        <p class="mt-1 text-sm text-ink-500">Fecha em {{ $selected->invoice->closing_on->format('d/m/Y') }} · vence em {{ $selected->invoice->due_on->format('d/m/Y') }}</p>
                        @unless ($selected->pending->isZero())
                            <p class="mt-1 text-sm text-pending-700" data-pending>Mais {{ $selected->pending->format() }} previstos, fora do total até você confirmar a cobrança</p>
                        @endunless
                        @unless ($selected->awaiting->isZero())
                            <p class="mt-1 text-sm text-pending-700" data-awaiting>Pagamento de {{ $selected->awaiting->format() }} a confirmar: chegou ao cartão e fica fora do pago até você juntar com a despesa do banco em <a href="{{ route('banking.index') }}" class="font-medium underline">Conexões bancárias</a></p>
                        @endunless
                        @unless ($selected->awaitingCarried->isZero())
                            <p class="mt-1 text-sm text-pending-700" data-awaiting-carried>Crédito de {{ $selected->awaitingCarried->format() }} a confirmar trazido da fatura anterior</p>
                        @endunless
                        @unless ($selected->carried->isZero())
                            <p class="mt-1 text-sm text-income-700" data-carried>Crédito de {{ $selected->carried->format() }} trazido da fatura anterior</p>
                        @endunless
                        @unless ($selected->creditLeft()->isZero())
                            <p class="mt-1 text-sm text-income-700" data-credit-left>Sobra {{ $selected->creditLeft()->format() }} de crédito para a próxima fatura</p>
                        @endunless
                    </div>
                    <div class="flex w-full flex-wrap items-center justify-between gap-4 sm:w-auto sm:flex-nowrap sm:gap-6">
                        <dl class="grid grid-cols-3 gap-4 text-right text-sm whitespace-nowrap sm:gap-6">
                            <div><dt class="text-ink-500">Total</dt><dd class="font-semibold text-ink-900 tabular-nums" data-total>{{ $selected->total->format() }}</dd></div>
                            <div>
                                <dt class="text-ink-500">Pago</dt>
                                <dd class="font-semibold text-income-600 tabular-nums">{{ $selected->paid->format() }}</dd>
                                @unless ($selected->awaiting->isZero())
                                    <dd class="text-xs whitespace-normal text-pending-700 tabular-nums" data-awaiting-paid>+ {{ $selected->awaiting->format() }} a confirmar</dd>
                                @endunless
                            </div>
                            <div><dt class="text-ink-500">Falta</dt><dd class="font-semibold text-ink-900 tabular-nums" data-remaining>{{ $selected->remaining()->format() }}</dd></div>
                        </dl>
                        @if (! $selected->remainingAfterAwaiting()->isZero())
                            <x-button wire:click="openPayment">Pagar fatura</x-button>
                        @elseif (! $selected->remaining()->isZero())
                            {{-- Paid by what came to the card: what is left is confirming it, not paying again. --}}
                            <x-button variant="secondary" :href="route('banking.index')" data-confirm-awaiting>Confirmar pagamento</x-button>
                        @endif
                    </div>
                </header>

                <ul class="divide-y divide-ink-100">
                    @forelse ($items as $item)
                        <li wire:key="item-{{ $item->id }}" id="invoice-item-{{ $item->id }}" tabindex="-1" class="outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-300 flex flex-wrap items-center gap-x-3 gap-y-2 px-5 py-3 text-sm sm:flex-nowrap">
                            <span class="w-14 shrink-0 text-ink-500 tabular-nums">{{ $item->occurred_on->format('d/m') }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium text-ink-900">{{ $item->description }}</p>
                                <p class="truncate text-xs text-ink-500">{{ $item->isTransfer() ? 'Pagamento' : (in_array($item->id, $awaitingIds, true) ? 'Pagamento a confirmar' : ($item->category?->name ?? 'Sem categoria')) }}{{ $item->paid ? '' : ' · pendente' }}</p>
                            </div>
                            <span @class(['shrink-0 font-semibold tabular-nums', 'text-income-600' => ! $item->amount->isNegative(), 'text-ink-900' => $item->amount->isNegative()])>
                                {{ $item->amount->negate()->format() }}
                            </span>
                            @unless ($item->paid || $item->isTransfer())
                                {{-- On phones the button gets its own row, so the description keeps the width. --}}
                                <div class="flex w-full justify-end sm:w-auto">
                                    <x-button variant="secondary" wire:click="confirm({{ $item->id }})" wire:loading.attr="disabled" :aria-label="'Confirmar a cobrança de '.$item->description">Confirmar</x-button>
                                </div>
                            @endunless
                        </li>
                    @empty
                        <li class="px-5 py-10 text-center text-sm text-ink-500">Nada nesta fatura.</li>
                    @endforelse
                </ul>
            </section>
        @else
            <section class="card px-6 py-10 text-center text-sm text-ink-500">Nenhum lançamento nesta fatura ainda.</section>
        @endif
    @endif

    @if ($showPayment && $selected)
        <x-modal title="Pagar fatura">
            <form wire:submit="pay" class="space-y-5" novalidate>
                <div>
                    <label for="pay-from" class="field-label">Sai da conta</label>
                    <select id="pay-from" wire:model="payFrom" class="field-input" autofocus @invalid('payFrom')>
                        <option value="">Escolha…</option>
                        @foreach ($sources as $source)
                            <option value="{{ $source->id }}">{{ $source->name }}</option>
                        @endforeach
                    </select>
                    @error('payFrom') <p id="{{ \App\Support\FieldError::id('payFrom') }}" class="field-error">{{ $message }}</p> @enderror
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="pay-amount" class="field-label">Valor</label>
                        <input id="pay-amount" type="text" inputmode="decimal" wire:model="payAmount" class="field-input tabular-nums" @invalid('payAmount')>
                        @error('payAmount') <p id="{{ \App\Support\FieldError::id('payAmount') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="pay-on" class="field-label">Data</label>
                        <input id="pay-on" type="date" wire:model="payOn" class="field-input" @invalid('payOn')>
                        @error('payOn') <p id="{{ \App\Support\FieldError::id('payOn') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
                @unless ($selected->awaiting->isZero())
                    <p class="rounded-xl bg-pending-50 px-3 py-2 text-sm text-pending-700" data-awaiting-hint>{{ $selected->awaiting->format() }} já chegaram ao cartão e esperam você confirmar em Conexões bancárias: o valor sugerido não conta de novo esse pagamento.</p>
                @endunless
                <p class="text-xs text-ink-500">O pagamento é uma transferência: sai da conta escolhida e libera o limite do cartão. Pagamento parcial também vale.</p>
                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="pay">Pagar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
