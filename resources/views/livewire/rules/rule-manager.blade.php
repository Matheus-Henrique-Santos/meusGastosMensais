<div>
    <x-page-header title="Regras de categorização" description="Categorize automaticamente o que vem dos extratos: a primeira regra que combinar decide.">
        <x-slot:actions>
            <x-button variant="secondary" wire:click="apply" wire:loading.attr="disabled" wire:target="apply" :disabled="$rules->isEmpty() || $uncategorized === 0">
                Aplicar aos {{ $uncategorized }} sem categoria
            </x-button>
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Nova regra
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($rules->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhuma regra ainda</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">Ex.: descrições com "uber" vão para Transporte, "ifood" para Alimentação. As regras valem na importação de extratos e quando você as aplica aqui — nunca trocam uma categoria escolhida por você.</p>
            <x-button wire:click="create" class="mt-6">Criar a primeira regra</x-button>
        </section>
    @else
        <ol class="card divide-y divide-ink-100">
            @foreach ($rules as $position => $rule)
                <li wire:key="rule-{{ $rule->id }}" class="flex items-center gap-4 px-4 py-3">
                    <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-ink-100 text-xs font-semibold text-ink-600 tabular-nums" title="Ordem de avaliação">{{ $position + 1 }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm text-ink-900">
                            Contém <span class="rounded-lg bg-brand-50 px-1.5 py-0.5 font-semibold text-brand-700">{{ $rule->contains }}</span>
                            → <span @class(['font-semibold', 'text-expense-600' => $rule->category->kind === \App\Enums\CategoryKind::Expense, 'text-income-600' => $rule->category->kind === \App\Enums\CategoryKind::Income])>{{ $rule->category->parent ? $rule->category->parent->name.' › ' : '' }}{{ $rule->category->name }}</span>
                        </p>
                        <p class="mt-0.5 truncate text-xs text-ink-500">
                            {{ $rule->account?->name ?? 'Qualquer conta' }}
                            @if ($rule->min_amount || $rule->max_amount)
                                · {{ $rule->min_amount ? 'de '.$rule->min_amount->format() : '' }} {{ $rule->max_amount ? 'até '.$rule->max_amount->format() : '' }}
                            @endif
                            @if ($rule->priority > 0)
                                · prioridade {{ $rule->priority }}
                            @endif
                        </p>
                    </div>
                    <div class="flex shrink-0 gap-1">
                        <button type="button" wire:click="edit({{ $rule->id }})" aria-label="Editar {{ $rule->contains }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                        <button type="button" wire:click="delete({{ $rule->id }})" aria-label="Excluir {{ $rule->contains }}" wire:confirm="Excluir esta regra? Lançamentos já categorizados não mudam."
                                class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                    </div>
                </li>
            @endforeach
        </ol>
        <p class="mt-3 px-1 text-xs text-ink-500">Ordem: maior prioridade primeiro; no empate, o texto mais específico (mais longo); depois a regra mais antiga. Regras de despesa só valem para saídas e as de receita, para entradas.</p>
    @endif

    @if ($showModal)
        <x-modal :title="$form->rule ? 'Editar regra' : 'Nova regra'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <label for="rule-contains" class="field-label">Se a descrição contém</label>
                    <input id="rule-contains" type="text" wire:model="form.contains" class="field-input" maxlength="80" autofocus placeholder="Ex.: uber, ifood, aluguel"
                           @invalid('form.contains')>
                    <p class="mt-1 text-xs text-ink-500">Maiúsculas, acentos e espaços repetidos não fazem diferença.</p>
                    @error('form.contains') <p id="{{ \App\Support\FieldError::id('form.contains') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="rule-category" class="field-label">Categorizar como</label>
                    <select id="rule-category" wire:model="form.categoryId" class="field-input" @invalid('form.categoryId')>
                        <option value="">Escolha…</option>
                        @foreach ($categories->groupBy(fn ($category) => $category->kind->label()) as $kind => $group)
                            <optgroup label="{{ $kind }}">
                                @foreach ($group as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                    @foreach ($category->children as $child)
                                        <option value="{{ $child->id }}">&nbsp;&nbsp;› {{ $child->name }}</option>
                                    @endforeach
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @error('form.categoryId') <p id="{{ \App\Support\FieldError::id('form.categoryId') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="rule-account" class="field-label">Só na conta</label>
                    <select id="rule-account" wire:model="form.accountId" class="field-input" @invalid('form.accountId')>
                        <option value="">Qualquer conta</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                    @error('form.accountId') <p id="{{ \App\Support\FieldError::id('form.accountId') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    @foreach (['minAmount' => 'Valor mínimo', 'maxAmount' => 'Valor máximo'] as $field => $label)
                        <div>
                            <label for="rule-{{ $field }}" class="field-label">{{ $label }}</label>
                            <input id="rule-{{ $field }}" type="text" inputmode="decimal" wire:model="form.{{ $field }}" class="field-input tabular-nums" placeholder="Opcional"
                                   @invalid('form.'.$field)>
                            @error('form.'.$field) <p id="{{ \App\Support\FieldError::id('form.'.$field) }}" class="field-error">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                    <div>
                        <label for="rule-priority" class="field-label">Prioridade</label>
                        <input id="rule-priority" type="number" min="0" max="100" wire:model="form.priority" class="field-input tabular-nums"
                               @invalid('form.priority')>
                        @error('form.priority') <p id="{{ \App\Support\FieldError::id('form.priority') }}" class="field-error">{{ $message }}</p> @enderror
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
