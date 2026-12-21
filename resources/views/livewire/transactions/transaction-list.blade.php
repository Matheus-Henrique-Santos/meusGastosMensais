<div>
    <x-page-header title="Lançamentos" description="Receitas, despesas e transferências do mês.">
        <x-slot:actions>
            <x-button variant="secondary" :href="route('imports.index')">Importar extrato</x-button>
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Novo lançamento
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    {{-- Month navigation and totals: stacked on phones so the balance never squeezes the month --}}
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex items-center gap-1">
            <button type="button" wire:click="previousMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Mês anterior">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 6l-6 6 6 6" /></svg>
            </button>
            <h2 class="min-w-44 text-center text-lg font-semibold text-ink-900 first-letter:uppercase">{{ $monthLabel }}</h2>
            <button type="button" wire:click="nextMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Próximo mês">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6" /></svg>
            </button>
        </div>
        <p class="text-sm text-ink-500 sm:text-right">Saldo atual nas contas <span class="block text-base font-semibold text-ink-900 tabular-nums">{{ $total->format() }}</span></p>
    </div>

    <div class="mb-6 grid gap-4 transition-opacity sm:grid-cols-3" wire:loading.class="opacity-60" wire:loading.attr="aria-busy" wire:target="previousMonth,nextMonth,accountFilter,categoryFilter,typeFilter,statusFilter" data-loading="totals">
        <div class="card p-5">
            <p class="text-sm font-medium text-ink-500">Receitas</p>
            <p class="mt-1 text-2xl font-semibold text-income-600 tabular-nums" data-total="income">{{ $summary->income->format() }}</p>
        </div>
        <div class="card p-5">
            <p class="text-sm font-medium text-ink-500">Despesas</p>
            <p class="mt-1 text-2xl font-semibold text-expense-600 tabular-nums" data-total="expenses">{{ $summary->expenses->negate()->format() }}</p>
        </div>
        <div class="card p-5">
            <p class="text-sm font-medium text-ink-500">Resultado do mês</p>
            <p @class(['mt-1 text-2xl font-semibold tabular-nums', 'text-expense-600' => $summary->result()->isNegative(), 'text-ink-900' => ! $summary->result()->isNegative()]) data-total="result">{{ $summary->result()->format() }}</p>
            @if ($summary->pendingCount > 0)
                <p class="mt-1 text-xs text-ink-500">{{ $summary->pendingCount }} {{ $summary->pendingCount === 1 ? 'lançamento pendente' : 'lançamentos pendentes' }}</p>
            @endif
        </div>
    </div>

    {{-- Filters --}}
    <div class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[repeat(4,minmax(0,1fr))_auto]">
        <select wire:model.live="accountFilter" class="field-input" aria-label="Filtrar por conta">
            <option value="">Todas as contas</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}">{{ $account->name }}</option>
            @endforeach
        </select>
        <select wire:model.live="categoryFilter" class="field-input" aria-label="Filtrar por categoria">
            <option value="">Todas as categorias</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}">{{ $category->name }}</option>
                @foreach ($category->children as $child)
                    <option value="{{ $child->id }}">&nbsp;&nbsp;› {{ $child->name }}</option>
                @endforeach
            @endforeach
        </select>
        <select wire:model.live="typeFilter" class="field-input" aria-label="Filtrar por tipo">
            <option value="">Todos os tipos</option>
            @foreach ($types as $type)
                <option value="{{ $type->value }}">{{ $type->label() }}</option>
            @endforeach
        </select>
        <select wire:model.live="statusFilter" class="field-input" aria-label="Filtrar por situação">
            <option value="">Pagos e pendentes</option>
            <option value="pagos">Só pagos</option>
            <option value="pendentes">Só pendentes</option>
        </select>
        <x-button variant="ghost" wire:click="clearFilters">Limpar</x-button>
    </div>

    @if ($days->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhum lançamento neste mês</h2>
            <p class="mt-2 max-w-sm text-sm text-ink-500">
                @if ($accounts->isEmpty())
                    Cadastre uma conta primeiro e depois registre receitas, despesas e transferências.
                @else
                    Registre receitas, despesas e transferências entre as suas contas.
                @endif
            </p>
            @if ($accounts->isEmpty())
                <x-button :href="route('accounts.index')" class="mt-6">Cadastrar conta</x-button>
            @else
                <x-button wire:click="create" class="mt-6">Novo lançamento</x-button>
            @endif
        </section>
    @else
        <div class="space-y-6 transition-opacity" wire:loading.class="opacity-60" wire:loading.attr="aria-busy" wire:target="previousMonth,nextMonth,accountFilter,categoryFilter,typeFilter,statusFilter" data-loading="list">
            @foreach ($days as $day => $entries)
                <section wire:key="day-{{ $day }}">
                    <h3 class="mb-2 px-1 text-xs font-semibold tracking-wide text-ink-500 uppercase">
                        {{ \Carbon\CarbonImmutable::parse($day)->locale('pt_BR')->translatedFormat('l, d \d\e F') }}
                    </h3>
                    <ul class="card divide-y divide-ink-100">
                        @foreach ($entries as $transaction)
                            @php
                                $incoming = ! $transaction->amount->isNegative();
                                $tone = match ($transaction->type) {
                                    \App\Enums\TransactionType::Income => 'bg-income-50 text-income-600',
                                    \App\Enums\TransactionType::Expense => 'bg-expense-50 text-expense-600',
                                    \App\Enums\TransactionType::Transfer => 'bg-brand-50 text-brand-600',
                                };
                            @endphp
                            <li wire:key="transaction-{{ $transaction->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 sm:flex-nowrap">
                                <span class="grid size-10 shrink-0 place-items-center rounded-2xl {{ $tone }}" title="{{ $transaction->type->label() }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true">
                                        @if ($transaction->isTransfer())
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 7h11l-3-3m3 13H6l3 3" />
                                        @elseif ($incoming)
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m-6 6l6-6 6 6" />
                                        @else
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m6-6l-6 6-6-6" />
                                        @endif
                                    </svg>
                                </span>

                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-medium text-ink-900">{{ $transaction->description }}</p>
                                    <p class="truncate text-sm text-ink-500">
                                        {{ $transaction->account->name }}
                                        @if ($transaction->category)
                                            · {{ $transaction->category->parent ? $transaction->category->parent->name.' › ' : '' }}{{ $transaction->category->name }}
                                        @elseif (! $transaction->isTransfer())
                                            · <span class="italic">Sem categoria</span>
                                        @endif
                                    </p>
                                </div>

                                <div class="text-right">
                                    <p @class(['font-semibold tabular-nums', 'text-income-600' => $incoming && ! $transaction->isTransfer(), 'text-expense-600' => ! $incoming && ! $transaction->isTransfer(), 'text-ink-700' => $transaction->isTransfer()])>
                                        {{ $transaction->amount->format() }}
                                    </p>
                                    @if ($transaction->isRefundCredit())
                                        <span class="mt-0.5 inline-block rounded-full bg-income-50 px-2 py-0.5 text-xs font-semibold text-income-700" title="Estorno devolvido pelo cartão">Pago</span>
                                    @else
                                        <button type="button" wire:click="togglePaid({{ $transaction->id }})"
                                                @class([
                                                    'mt-0.5 rounded-full px-2 py-0.5 text-xs font-semibold transition',
                                                    'bg-income-50 text-income-700 hover:bg-income-100' => $transaction->paid,
                                                    'bg-pending-50 text-pending-700 hover:bg-pending-100' => ! $transaction->paid,
                                                ])
                                                aria-pressed="{{ $transaction->paid ? 'true' : 'false' }}"
                                                aria-label="{{ $transaction->paid ? 'Pago' : 'Pendente' }}: {{ $transaction->description }}"
                                                title="Clique para marcar como {{ $transaction->paid ? 'pendente' : 'pago' }}">
                                            {{ $transaction->paid ? 'Pago' : 'Pendente' }}
                                        </button>
                                    @endif
                                </div>

                                {{-- On phones the actions get their own row, so the description keeps the width. --}}
                                <div class="-mb-1 flex w-full shrink-0 justify-end gap-1 sm:mb-0 sm:w-auto" data-actions>
                                    @if ($transaction->isInstallment())
                                        <button type="button" wire:click="refund({{ $transaction->id }})" aria-label="Estornar {{ $transaction->description }}"
                                                wire:confirm="Estornar a compra? As parcelas ainda não faturadas serão canceladas e as já faturadas voltam como crédito na fatura aberta."
                                                class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Estornar</button>
                                    @elseif (! $transaction->isRefundCredit())
                                        <button type="button" wire:click="edit({{ $transaction->id }})" aria-label="Editar {{ $transaction->description }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                                    @endif
                                    @unless ($transaction->isTransfer() || $transaction->isRefundCredit())
                                        <a href="{{ route('rules.index', ['lancamento' => $transaction->id]) }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-brand-700 hover:bg-brand-50" title="Criar uma regra a partir deste lançamento">Regra</a>
                                    @endunless
                                    @unless ($transaction->isInstallment())
                                        <button type="button" wire:click="delete({{ $transaction->id }})" aria-label="Excluir {{ $transaction->description }}"
                                                wire:confirm="{{ $transaction->isTransfer() ? 'Excluir esta transferência? As duas pontas serão removidas.' : 'Excluir este lançamento?' }}"
                                                class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                                    @endunless
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    @endif

    @if ($legacyRefund !== null)
        <x-modal title="Estornar compra antiga" close="cancelLegacyRefund">
            <p class="text-sm text-ink-700">
                Esta compra foi lançada antes de o estorno creditar as parcelas já faturadas.
                Se você já lançou esse crédito à mão, cancele só as parcelas futuras para não creditar duas vezes.
            </p>
            <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <x-button variant="secondary" wire:click="cancelLegacyRefund">Voltar</x-button>
                <x-button variant="secondary" wire:click="refund({{ $legacyRefund }}, 'keep')" wire:loading.attr="disabled" wire:target="refund">Já lancei: só cancelar as futuras</x-button>
                <x-button wire:click="refund({{ $legacyRefund }}, 'credit')" wire:loading.attr="disabled" wire:target="refund" autofocus>Creditar as faturadas</x-button>
            </div>
        </x-modal>
    @endif

    @if ($showModal)
        @php
            $editingTransfer = (bool) $form->transaction?->isTransfer();
        @endphp
        <x-modal :title="$form->transaction ? 'Editar lançamento' : 'Novo lançamento'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <fieldset>
                    <legend class="sr-only">Tipo</legend>
                    <div role="radiogroup" aria-label="Tipo" class="grid grid-cols-3 gap-1 rounded-2xl bg-ink-100 p-1" @invalid('form.type')>
                        @foreach ($types as $type)
                            @php
                                $selected = $form->type === $type->value;
                                // Editing cannot turn a transfer into income/expense or the other way round.
                                $locked = $form->transaction && ($editingTransfer xor $type === \App\Enums\TransactionType::Transfer);
                            @endphp
                            <label @class([
                                'flex cursor-pointer items-center justify-center rounded-xl px-2 py-2 text-sm font-semibold transition has-disabled:cursor-not-allowed has-disabled:opacity-40 has-focus-visible:ring-2 has-focus-visible:ring-brand-500 has-focus-visible:ring-offset-1',
                                'bg-white text-ink-900 shadow-sm' => $selected,
                                'text-ink-500 hover:text-ink-800' => ! $selected,
                            ])>
                                <input type="radio" wire:model.live="form.type" value="{{ $type->value }}" class="sr-only" @disabled($locked)>
                                {{ $type->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('form.type') <p id="{{ \App\Support\FieldError::id('form.type') }}" class="field-error">{{ $message }}</p> @enderror
                </fieldset>

                <div>
                    <label for="transaction-description" class="field-label">Descrição</label>
                    <input id="transaction-description" type="text" wire:model="form.description" class="field-input" maxlength="140" autofocus
                           placeholder="Ex.: Mercado, Salário, Aluguel" @invalid('form.description')>
                    @error('form.description') <p id="{{ \App\Support\FieldError::id('form.description') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="transaction-amount" class="field-label">Valor</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute inset-y-0 left-3.5 flex items-center text-sm text-ink-500">R$</span>
                            <input id="transaction-amount" type="text" inputmode="decimal" wire:model="form.amount" class="field-input pl-10 tabular-nums" placeholder="0,00"
                                   @invalid('form.amount')>
                        </div>
                        @error('form.amount') <p id="{{ \App\Support\FieldError::id('form.amount') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="transaction-date" class="field-label">Data</label>
                        <input id="transaction-date" type="date" wire:model="form.occurredOn" class="field-input" @invalid('form.occurredOn')>
                        @error('form.occurredOn') <p id="{{ \App\Support\FieldError::id('form.occurredOn') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div @class(['grid gap-4', 'sm:grid-cols-2' => $form->type === 'transfer'])>
                    <div>
                        <label for="transaction-account" class="field-label">{{ $form->type === 'transfer' ? 'Sai de' : 'Conta' }}</label>
                        <select id="transaction-account" wire:model.live="form.accountId" class="field-input" @invalid('form.accountId')>
                            <option value="">Escolha…</option>
                            @foreach ($accounts as $account)
                                @if (! $account->isArchived() || (string) $account->id === $form->accountId)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endif
                            @endforeach
                        </select>
                        @error('form.accountId') <p id="{{ \App\Support\FieldError::id('form.accountId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>

                    @if ($form->type === 'transfer')
                        <div>
                            <label for="transaction-to-account" class="field-label">Entra em</label>
                            <select id="transaction-to-account" wire:model.live="form.toAccountId" class="field-input" @invalid('form.toAccountId')>
                                <option value="">Escolha…</option>
                                @foreach ($accounts as $account)
                                    @if (! $account->isArchived() || (string) $account->id === $form->toAccountId)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('form.toAccountId') <p id="{{ \App\Support\FieldError::id('form.toAccountId') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>

                @if ($paidInvoices !== [])
                    <div>
                        <label for="transaction-invoice" class="field-label">Fatura paga</label>
                        <select id="transaction-invoice" wire:model="form.invoiceId" class="field-input" @invalid('form.invoiceId', 'transaction-invoice-hint')>
                            <option value="">Automática (a mais antiga ainda a pagar)</option>
                            @foreach ($paidInvoices as $invoice)
                                <option value="{{ $invoice->invoice->id }}">
                                    {{ $invoice->invoice->reference_month->format('m/Y') }} · {{ $invoice->status()->label() }} · falta {{ $invoice->remaining()->format() }}
                                </option>
                            @endforeach
                        </select>
                        <p id="transaction-invoice-hint" class="mt-1 text-xs text-ink-500">Dinheiro que entra no cartão abate uma fatura.</p>
                        @error('form.invoiceId') <p id="{{ \App\Support\FieldError::id('form.invoiceId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if ($form->type !== 'transfer')
                    <div>
                        <label for="transaction-category" class="field-label">Categoria</label>
                        <select id="transaction-category" wire:model="form.categoryId" class="field-input" @invalid('form.categoryId')>
                            <option value="">Sem categoria</option>
                            @foreach ($categories->where('kind', \App\Enums\TransactionType::tryFrom($form->type)?->categoryKind()) as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @foreach ($category->children as $child)
                                    <option value="{{ $child->id }}">&nbsp;&nbsp;› {{ $child->name }}</option>
                                @endforeach
                            @endforeach
                        </select>
                        @error('form.categoryId') <p id="{{ \App\Support\FieldError::id('form.categoryId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if ($canSplit)
                    <div class="max-w-40">
                        <label for="transaction-installments" class="field-label">Parcelas</label>
                        <select id="transaction-installments" wire:model="form.installments" class="field-input" @invalid('form.installments')>
                            @foreach (range(1, \App\Finance\Ledger::MAX_INSTALLMENTS) as $n)
                                <option value="{{ $n }}">{{ $n === 1 ? 'À vista' : $n.'×' }}</option>
                            @endforeach
                        </select>
                        @error('form.installments') <p id="{{ \App\Support\FieldError::id('form.installments') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endif

                <label class="flex items-center gap-2 text-sm text-ink-700">
                    <input type="checkbox" wire:model="form.paid" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-200">
                    Já foi {{ $form->type === 'income' ? 'recebido' : 'pago' }}
                    <span class="text-ink-500">(pendentes não entram no saldo)</span>
                </label>

                {{-- What the import could not tell, or told wrong. --}}
                @if ($payableCards->isNotEmpty())
                    <div class="rounded-2xl bg-ink-50 p-4" data-card-payment>
                        <label for="transaction-paid-card" class="field-label">Pagou a fatura de um cartão?</label>
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <select id="transaction-paid-card" wire:model="paidCardId" class="field-input" @invalid('paidCardId', 'transaction-paid-card-hint')>
                                <option value="">Escolha o cartão…</option>
                                @foreach ($payableCards as $card)
                                    <option value="{{ $card->id }}">{{ $card->name }}</option>
                                @endforeach
                            </select>
                            <x-button variant="secondary" class="shrink-0" wire:click="markAsCardPayment" wire:loading.attr="disabled" wire:target="markAsCardPayment">É pagamento de fatura</x-button>
                        </div>
                        @error('paidCardId') <p id="{{ \App\Support\FieldError::id('paidCardId') }}" class="field-error">{{ $message }}</p> @enderror
                        <p id="transaction-paid-card-hint" class="mt-2 text-xs text-ink-600">As compras já contam no cartão; o pagamento vira uma transferência para ele e deixa de somar como despesa.</p>
                    </div>
                @elseif ($cardPaid !== null)
                    <div class="flex flex-col gap-2 rounded-2xl bg-ink-50 p-4 sm:flex-row sm:items-center sm:justify-between" data-card-payment>
                        <p class="text-sm text-ink-700">Conta como pagamento da fatura de <strong>{{ $cardPaid->name }}</strong>.</p>
                        <x-button variant="secondary" class="shrink-0" wire:click="unmarkCardPayment" wire:loading.attr="disabled" wire:target="unmarkCardPayment"
                                  wire:confirm="Voltar a ser uma despesa? O valor deixa de abater a fatura do cartão.">Não é, voltar a ser despesa</x-button>
                    </div>
                @endif

                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
