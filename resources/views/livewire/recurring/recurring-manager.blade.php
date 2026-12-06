<div>
    <x-page-header title="Recorrências" description="Contas fixas e receitas que se repetem. Elas entram como pendentes nos lançamentos com 30 dias de antecedência.">
        <x-slot:actions>
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Nova recorrência
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($recurrences->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhuma recorrência ainda</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">Cadastre aluguel, salário, academia, streaming… Os lançamentos aparecem sozinhos como pendentes; é só marcar como pagos quando acontecerem.</p>
            <x-button wire:click="create" class="mt-6">Cadastrar a primeira</x-button>
        </section>
    @else
        <ul class="card divide-y divide-ink-100">
            @foreach ($recurrences as $recurring)
                @php($next = $recurring->nextOn($today))
                <li wire:key="recurring-{{ $recurring->id }}" class="flex items-center gap-4 px-4 py-3">
                    <span @class([
                        'grid size-10 shrink-0 place-items-center rounded-xl',
                        'bg-expense-50 text-expense-600' => $recurring->type === \App\Enums\TransactionType::Expense,
                        'bg-income-50 text-income-600' => $recurring->type === \App\Enums\TransactionType::Income,
                    ])>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 12a8 8 0 0114-5.3M20 12a8 8 0 01-14 5.3M18 3v4h-4M6 21v-4h4" /></svg>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink-900">{{ $recurring->description }}</p>
                        <p class="mt-0.5 truncate text-xs text-ink-500">
                            {{ $recurring->describe() }} · {{ $recurring->account->name }}
                            @if ($recurring->category)
                                · {{ $recurring->category->fullName() }}
                            @endif
                        </p>
                        <p class="mt-0.5 text-xs text-ink-500">
                            @if ($next)
                                Próxima: <span class="font-medium text-ink-700">{{ $next->format('d/m/Y') }}</span>
                            @else
                                <span class="rounded-md bg-ink-100 px-1.5 py-0.5 font-medium text-ink-600">Encerrada</span>
                            @endif
                            @if ($recurring->ends_on)
                                · até {{ $recurring->ends_on->format('d/m/Y') }}
                            @endif
                            @if ($recurring->account->isArchived())
                                · <span class="text-pending-700">conta arquivada: pausada</span>
                            @endif
                        </p>
                    </div>
                    <p @class([
                        'shrink-0 text-sm font-semibold tabular-nums',
                        'text-expense-600' => $recurring->type === \App\Enums\TransactionType::Expense,
                        'text-income-600' => $recurring->type === \App\Enums\TransactionType::Income,
                    ])>{{ $recurring->type === \App\Enums\TransactionType::Expense ? '-' : '+' }}{{ $recurring->amount->format() }}</p>
                    <div class="flex shrink-0 gap-1">
                        <button type="button" wire:click="edit({{ $recurring->id }})" aria-label="Editar {{ $recurring->description }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                        <button type="button" wire:click="delete({{ $recurring->id }})" aria-label="Excluir {{ $recurring->description }}" wire:confirm="Excluir esta recorrência? Os lançamentos pendentes a partir de hoje saem; os anteriores ficam."
                                class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 px-1 text-xs text-ink-500">Editar muda só o que vem pela frente: lançamentos já passados ou pagos não são alterados. Dia 29, 30 ou 31 cai no último dia dos meses mais curtos.</p>
    @endif

    @if ($showModal)
        <x-modal :title="$form->recurring ? 'Editar recorrência' : 'Nova recorrência'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div class="grid grid-cols-2 gap-2 rounded-xl bg-ink-100 p-1" role="radiogroup" aria-label="Tipo">
                    @foreach (['expense' => 'Despesa', 'income' => 'Receita'] as $value => $label)
                        <label @class([
                            'cursor-pointer rounded-lg px-3 py-2 text-center text-sm font-semibold transition',
                            'bg-white shadow-sm '.($value === 'expense' ? 'text-expense-600' : 'text-income-600') => $form->type === $value,
                            'text-ink-500 hover:text-ink-800' => $form->type !== $value,
                        ])>
                            <input type="radio" wire:model.live="form.type" value="{{ $value }}" class="sr-only"> {{ $label }}
                        </label>
                    @endforeach
                </div>

                <div>
                    <label for="recurring-description" class="field-label">Descrição</label>
                    <input id="recurring-description" type="text" wire:model="form.description" class="field-input" maxlength="140" autofocus placeholder="Ex.: Aluguel, Salário, Academia"
                           @invalid('form.description')>
                    @error('form.description') <p id="{{ \App\Support\FieldError::id('form.description') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="recurring-amount" class="field-label">Valor</label>
                        <input id="recurring-amount" type="text" inputmode="decimal" wire:model="form.amount" class="field-input tabular-nums" placeholder="0,00"
                               @invalid('form.amount')>
                        @error('form.amount') <p id="{{ \App\Support\FieldError::id('form.amount') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="recurring-frequency" class="field-label">Repete</label>
                        <select id="recurring-frequency" wire:model="form.frequency" class="field-input" @invalid('form.frequency')>
                            @foreach (\App\Enums\Frequency::cases() as $frequency)
                                <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                            @endforeach
                        </select>
                        @error('form.frequency') <p id="{{ \App\Support\FieldError::id('form.frequency') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="recurring-account" class="field-label">Conta</label>
                        <select id="recurring-account" wire:model="form.accountId" class="field-input" @invalid('form.accountId')>
                            <option value="">Escolha…</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                        @error('form.accountId') <p id="{{ \App\Support\FieldError::id('form.accountId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="recurring-category" class="field-label">Categoria</label>
                        <select id="recurring-category" wire:model="form.categoryId" class="field-input" @invalid('form.categoryId')>
                            <option value="">Sem categoria</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @foreach ($category->children as $child)
                                    <option value="{{ $child->id }}">&nbsp;&nbsp;› {{ $child->name }}</option>
                                @endforeach
                            @endforeach
                        </select>
                        @error('form.categoryId') <p id="{{ \App\Support\FieldError::id('form.categoryId') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="recurring-starts" class="field-label">Primeira vez em</label>
                        <input id="recurring-starts" type="date" wire:model="form.startsOn" class="field-input" @invalid('form.startsOn')>
                        @error('form.startsOn') <p id="{{ \App\Support\FieldError::id('form.startsOn') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="recurring-ends" class="field-label">Termina em</label>
                        <input id="recurring-ends" type="date" wire:model="form.endsOn" class="field-input" @invalid('form.endsOn')>
                        <p class="mt-1 text-xs text-ink-500">Deixe em branco se não tem fim.</p>
                        @error('form.endsOn') <p id="{{ \App\Support\FieldError::id('form.endsOn') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
