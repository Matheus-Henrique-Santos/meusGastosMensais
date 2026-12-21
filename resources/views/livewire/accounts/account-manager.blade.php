<div>
    <x-page-header title="Contas" description="Onde o seu dinheiro está: bancos, poupança, carteira e cartões.">
        <x-slot:actions>
            @if ($archivedCount > 0)
                <label class="flex items-center gap-2 text-sm text-ink-600">
                    <input type="checkbox" wire:model.live="showArchived" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-200">
                    Mostrar arquivadas ({{ $archivedCount }})
                </label>
            @endif
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Nova conta
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($accounts->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhuma conta ainda</h2>
            <p class="mt-2 max-w-sm text-sm text-ink-500">Cadastre a sua conta corrente, a poupança, o dinheiro da carteira e os cartões de crédito.</p>
            <x-button wire:click="create" class="mt-6">Cadastrar a primeira conta</x-button>
        </section>
    @else
        <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($accounts as $account)
                <li wire:key="account-{{ $account->id }}" @class(['card flex flex-col p-5', 'bg-ink-50 shadow-none' => $account->isArchived()])>
                    <div class="flex items-start gap-3">
                        <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-5" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="{{ $account->type->icon() }}" />
                            </svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold text-ink-900">{{ $account->name }}</p>
                            <p class="text-sm text-ink-500">
                                {{ $account->type->label() }}
                                @if ($account->isArchived())
                                    · <span class="font-medium">Arquivada</span>
                                @endif
                            </p>
                        </div>
                    </div>

                    @php($balance = $balances[$account->id])
                    <div class="mt-5">
                        <p class="text-xs font-medium tracking-wide text-ink-500 uppercase">Saldo atual</p>
                        <p @class([
                            'mt-0.5 text-xl font-semibold tabular-nums',
                            'text-expense-600' => $balance->isNegative(),
                            'text-ink-900' => ! $balance->isNegative(),
                        ]) data-balance="{{ $account->id }}">{{ $balance->format() }}</p>
                        @if ($account->credit_limit !== null)
                            <p class="mt-1 text-xs text-ink-500" data-available="{{ $account->id }}">Limite disponível {{ $account->credit_limit->add($balance)->format() }} de {{ $account->credit_limit->format() }}</p>
                        @else
                            <p class="mt-1 text-xs text-ink-500">Saldo inicial {{ $account->opening_balance->format() }}</p>
                        @endif
                    </div>

                    <div class="mt-5 flex flex-wrap gap-1 border-t border-ink-100 pt-4">
                        <x-button variant="ghost" :href="route('transactions.index', ['conta' => $account->id])">Lançamentos</x-button>
                        @if ($account->billingCycle())
                            <x-button variant="ghost" :href="route('cards.show', $account)">Faturas</x-button>
                        @endif
                        <x-button variant="ghost" wire:click="edit({{ $account->id }})" aria-label="Editar {{ $account->name }}">Editar</x-button>
                        @if ($account->isArchived())
                            <x-button variant="ghost" wire:click="restore({{ $account->id }})" aria-label="Reativar {{ $account->name }}">Reativar</x-button>
                        @else
                            <x-button variant="ghost" wire:click="archive({{ $account->id }})" aria-label="Arquivar {{ $account->name }}">Arquivar</x-button>
                        @endif
                        <x-button variant="ghost" class="ml-auto text-expense-600 hover:bg-expense-50 hover:text-expense-700"
                                  wire:click="delete({{ $account->id }})" aria-label="Excluir {{ $account->name }}"
                                  wire:confirm="Excluir a conta {{ $account->name }}? Esta ação não pode ser desfeita.">Excluir</x-button>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($showModal)
        <x-modal :title="$form->account ? 'Editar conta' : 'Nova conta'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <label for="account-name" class="field-label">Nome</label>
                    <input id="account-name" type="text" wire:model="form.name" class="field-input" maxlength="60" placeholder="Ex.: Nubank, Carteira" autofocus
                           @invalid('form.name')>
                    @error('form.name') <p id="{{ \App\Support\FieldError::id('form.name') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="account-type" class="field-label">Tipo</label>
                    <select id="account-type" wire:model.live="form.type" class="field-input" @invalid('form.type')>
                        @foreach ($types as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('form.type') <p id="{{ \App\Support\FieldError::id('form.type') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="account-opening-balance" class="field-label">Saldo inicial</label>
                    <div class="relative">
                        <span class="pointer-events-none absolute inset-y-0 left-3.5 flex items-center text-sm text-ink-500">R$</span>
                        <input id="account-opening-balance" type="text" inputmode="decimal" wire:model="form.openingBalance" class="field-input pl-10 tabular-nums" placeholder="0,00"
                               @invalid('form.openingBalance')>
                    </div>
                    <p class="mt-1.5 text-xs text-ink-500">Quanto havia na conta antes do primeiro lançamento. Use "-" para saldo negativo.</p>
                    @error('form.openingBalance') <p id="{{ \App\Support\FieldError::id('form.openingBalance') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                @if ($form->type === 'credit_card')
                    <div class="grid gap-4 rounded-2xl bg-brand-50/60 p-4 sm:grid-cols-3">
                        <div>
                            <label for="account-closing-day" class="field-label">Fecha no dia</label>
                            <input id="account-closing-day" type="number" min="1" max="31" wire:model="form.closingDay" class="field-input tabular-nums" @invalid('form.closingDay')>
                            @error('form.closingDay') <p id="{{ \App\Support\FieldError::id('form.closingDay') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="account-due-day" class="field-label">Vence no dia</label>
                            <input id="account-due-day" type="number" min="1" max="31" wire:model="form.dueDay" class="field-input tabular-nums" @invalid('form.dueDay')>
                            @error('form.dueDay') <p id="{{ \App\Support\FieldError::id('form.dueDay') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="account-credit-limit" class="field-label">Limite</label>
                            <input id="account-credit-limit" type="text" inputmode="decimal" wire:model="form.creditLimit" class="field-input tabular-nums" placeholder="0,00" @invalid('form.creditLimit')>
                            @error('form.creditLimit') <p id="{{ \App\Support\FieldError::id('form.creditLimit') }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <p class="text-xs text-ink-600 sm:col-span-3">Compras a partir do dia do fechamento entram na fatura seguinte.</p>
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
