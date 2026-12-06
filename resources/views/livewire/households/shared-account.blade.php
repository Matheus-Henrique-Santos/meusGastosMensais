<div>
    <x-page-header :title="$account->name" :description="$isOwner ? 'Sua conta, como a família vê.' : 'Conta de '.$owner.', compartilhada com a família.'">
        <x-slot:actions>
            <x-button variant="secondary" :href="route('households.index')">Voltar para Família</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-1">
            <button type="button" wire:click="previousMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Mês anterior">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 6l-6 6 6 6" /></svg>
            </button>
            <h2 class="min-w-44 text-center text-lg font-semibold text-ink-900 first-letter:uppercase">{{ $monthLabel }}</h2>
            <button type="button" wire:click="nextMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Próximo mês">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6" /></svg>
            </button>
        </div>
        <p class="text-right text-sm text-ink-500">Saldo atual <span class="block text-base font-semibold text-ink-900 tabular-nums" data-balance>{{ $balance->format() }}</span></p>
    </div>

    <div @class(['grid gap-6', 'lg:grid-cols-[minmax(0,1fr)_22rem]' => $canRecord])>
        <section class="card overflow-hidden" aria-label="Lançamentos do mês">
            @if ($transactions->isEmpty())
                <p class="px-6 py-14 text-center text-sm text-ink-500">Nenhum lançamento nesta conta em {{ $monthLabel }}.</p>
            @else
                <ul class="divide-y divide-ink-100">
                    @foreach ($transactions as $transaction)
                        @php($incoming = ! $transaction->amount->isNegative())
                        <li wire:key="shared-transaction-{{ $transaction->id }}" class="flex items-center gap-3 px-4 py-3">
                            <span class="w-12 shrink-0 text-center text-sm font-semibold text-ink-500 tabular-nums">{{ $transaction->occurred_on->format('d/m') }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium text-ink-900">{{ $transaction->description }}</p>
                                <p class="truncate text-sm text-ink-500">
                                    {{ $transaction->isTransfer() ? 'Transferência' : ($transaction->category?->name ?? 'Sem categoria') }}
                                    · {{ $transaction->creator ? 'por '.$transaction->creator->name : 'automático' }}
                                    @unless ($transaction->paid) · <span class="font-medium text-pending-700">pendente</span> @endunless
                                </p>
                            </div>
                            <p @class(['shrink-0 font-semibold tabular-nums', 'text-income-600' => $incoming && ! $transaction->isTransfer(), 'text-expense-600' => ! $incoming && ! $transaction->isTransfer(), 'text-ink-700' => $transaction->isTransfer()])>
                                {{ $transaction->amount->format() }}
                            </p>
                            @if (in_array($transaction->id, $deletable, true))
                                <button type="button" wire:click="delete({{ $transaction->id }})" wire:confirm="Excluir este lançamento?"
                                        class="shrink-0 rounded-lg p-1.5 text-ink-500 hover:bg-expense-50 hover:text-expense-600" aria-label="Excluir {{ $transaction->description }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5h6v2m-8 0l1 12h8l1-12" /></svg>
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($canRecord)
            <section class="card h-fit p-6" aria-labelledby="record-title">
                <h2 id="record-title" class="font-semibold text-ink-900">Novo lançamento</h2>
                <p class="mt-1 text-sm text-ink-500">Entra nas contas de {{ $isOwner ? 'você' : $owner }}, com o seu nome.</p>

                <form wire:submit="record" class="mt-5 space-y-4" novalidate>
                    <div class="grid grid-cols-2 gap-2 rounded-xl bg-ink-100 p-1" role="radiogroup" aria-label="Tipo">
                        <label @class(['cursor-pointer rounded-lg px-3 py-2 text-center text-sm font-semibold transition', 'bg-white text-expense-600 shadow-sm' => $type === 'expense', 'text-ink-600' => $type !== 'expense'])>
                            <input type="radio" wire:model.live="type" value="expense" class="sr-only"> Despesa
                        </label>
                        <label @class(['cursor-pointer rounded-lg px-3 py-2 text-center text-sm font-semibold transition', 'bg-white text-income-600 shadow-sm' => $type === 'income', 'text-ink-600' => $type !== 'income'])>
                            <input type="radio" wire:model.live="type" value="income" class="sr-only"> Receita
                        </label>
                    </div>

                    <div>
                        <label for="shared-description" class="field-label">Descrição</label>
                        <input id="shared-description" type="text" wire:model="description" maxlength="140" class="field-input" placeholder="Ex.: Mercado"
                               @invalid('description')>
                        @error('description') <p id="{{ \App\Support\FieldError::id('description') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label for="shared-amount" class="field-label">Valor</label>
                            <input id="shared-amount" type="text" inputmode="decimal" wire:model="amount" class="field-input tabular-nums" placeholder="0,00"
                                   @invalid('amount')>
                            @error('amount') <p id="{{ \App\Support\FieldError::id('amount') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="shared-date" class="field-label">Data</label>
                            <input id="shared-date" type="date" wire:model="occurredOn" class="field-input" @invalid('occurredOn')>
                            @error('occurredOn') <p id="{{ \App\Support\FieldError::id('occurredOn') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label for="shared-category" class="field-label">Categoria</label>
                        <select id="shared-category" wire:model="categoryId" class="field-input" @invalid('categoryId')>
                            <option value="">Sem categoria</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @foreach ($category->children as $child)
                                    <option value="{{ $child->id }}">&nbsp;&nbsp;› {{ $child->name }}</option>
                                @endforeach
                            @endforeach
                        </select>
                        @error('categoryId') <p id="{{ \App\Support\FieldError::id('categoryId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <label class="flex items-center gap-2 text-sm text-ink-700">
                        <input type="checkbox" wire:model="paid" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-500"> Já foi pago
                    </label>

                    <x-button type="submit" class="w-full" wire:loading.attr="disabled" wire:target="record">Lançar</x-button>
                </form>
            </section>
        @endif
    </div>
</div>
