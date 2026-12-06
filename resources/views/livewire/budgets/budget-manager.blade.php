<div>
    <x-page-header title="Orçamentos" description="Quanto você planeja gastar por categoria e quanto já foi. Avisamos ao chegar a 80% e ao passar de 100%.">
        <x-slot:actions>
            <x-button variant="secondary" wire:click="copyPrevious" wire:loading.attr="disabled" wire:target="copyPrevious" :disabled="! $canCopy">
                Copiar do mês anterior
            </x-button>
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Novo orçamento
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($alerts->isNotEmpty())
        <section class="mb-6 rounded-(--radius-card) border border-pending-100 bg-pending-50 p-4" aria-label="Alertas de orçamento">
            <div class="flex items-start justify-between gap-4">
                <ul class="space-y-1.5 text-sm text-pending-700">
                    @foreach ($alerts as $alert)
                        <li wire:key="alert-{{ $alert->id }}" class="flex items-center gap-2">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4 shrink-0" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.9L2.4 18a2 2 0 001.7 3h15.8a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z" /></svg>
                            <span>{{ $alert->data['headline'] ?? '' }}</span>
                        </li>
                    @endforeach
                </ul>
                <button type="button" wire:click="dismissAlerts" class="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-pending-700 hover:bg-pending-100">Marcar como lidos</button>
            </div>
        </section>
    @endif

    <div class="mb-6 flex items-center justify-between gap-3">
        <div class="flex items-center gap-1">
            <button type="button" wire:click="previousMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Mês anterior">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 6l-6 6 6 6" /></svg>
            </button>
            <h2 class="min-w-44 text-center text-lg font-semibold text-ink-900 first-letter:uppercase">{{ $monthLabel }}</h2>
            <button type="button" wire:click="nextMonth" class="rounded-xl p-2 text-ink-500 hover:bg-white hover:text-ink-900" aria-label="Próximo mês">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6" /></svg>
            </button>
        </div>
    </div>

    @if ($lines->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <h2 class="text-lg font-semibold text-ink-900">Nenhum orçamento neste mês</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">Defina um teto para as categorias que mais pesam — Alimentação, Transporte, Lazer. O orçamento de uma categoria inclui as subcategorias dela.</p>
            <div class="mt-6 flex gap-2">
                @if ($canCopy)
                    <x-button variant="secondary" wire:click="copyPrevious">Copiar do mês anterior</x-button>
                @endif
                <x-button wire:click="create">Criar orçamento</x-button>
            </div>
        </section>
    @else
        <div class="mb-6 grid gap-4 sm:grid-cols-3">
            <div class="card p-5">
                <p class="text-sm font-medium text-ink-500">Planejado</p>
                <p class="mt-1 text-2xl font-semibold text-ink-900 tabular-nums" data-total="planned">{{ $planned->format() }}</p>
            </div>
            <div class="card p-5">
                <p class="text-sm font-medium text-ink-500">Gasto</p>
                <p class="mt-1 text-2xl font-semibold text-expense-600 tabular-nums" data-total="spent">{{ $spent->format() }}</p>
            </div>
            <div class="card p-5">
                <p class="text-sm font-medium text-ink-500">Disponível</p>
                @php($available = $planned->subtract($spent))
                <p @class(['mt-1 text-2xl font-semibold tabular-nums', 'text-expense-600' => $available->isNegative(), 'text-income-600' => ! $available->isNegative()]) data-total="available">{{ $available->format() }}</p>
            </div>
        </div>

        <ul class="card divide-y divide-ink-100">
            @foreach ($lines as $line)
                @php($status = $line->status())
                <li wire:key="budget-{{ $line->budget->id }}" class="px-4 py-4" data-budget="{{ $line->budget->category->fullName() }}" data-status="{{ $status }}">
                    <div class="flex items-center gap-4">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-baseline justify-between gap-3">
                                <p class="truncate text-sm font-semibold text-ink-900">{{ $line->budget->category->fullName() }}</p>
                                <p class="shrink-0 text-sm tabular-nums text-ink-600">
                                    <span @class(['font-semibold', 'text-expense-600' => $status === 'over', 'text-pending-700' => $status === 'warning', 'text-ink-900' => $status === 'ok'])>{{ $line->spent->format() }}</span>
                                    de {{ $line->planned()->format() }}
                                </p>
                            </div>
                            <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-ink-100" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ min(100, $line->percent()) }}" aria-label="{{ $line->percent() }}% do orçamento">
                                <div @class(['h-full rounded-full transition-all', 'bg-income-500' => $status === 'ok', 'bg-pending-500' => $status === 'warning', 'bg-expense-500' => $status === 'over'])
                                     style="width: {{ min(100, $line->percent()) }}%"></div>
                            </div>
                            <p class="mt-1.5 text-xs text-ink-500">
                                {{ $line->percent() }}% ·
                                @if ($line->remaining()->isNegative())
                                    <span class="font-semibold text-expense-600">{{ $line->remaining()->negate()->format() }} acima do planejado</span>
                                @else
                                    restam {{ $line->remaining()->format() }}
                                @endif
                            </p>
                        </div>
                        <div class="flex shrink-0 gap-1">
                            <button type="button" wire:click="edit({{ $line->budget->id }})" aria-label="Editar {{ $line->budget->category->fullName() }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                            <button type="button" wire:click="delete({{ $line->budget->id }})" aria-label="Excluir {{ $line->budget->category->fullName() }}" wire:confirm="Excluir este orçamento? Os lançamentos não mudam."
                                    class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 px-1 text-xs text-ink-500">Contam só despesas pagas do mês. Transferências e pagamentos de fatura não entram; compras parceladas contam no mês de cada parcela.</p>
    @endif

    @if ($showModal)
        <x-modal :title="$form->budget ? 'Editar orçamento' : 'Novo orçamento'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <label for="budget-category" class="field-label">Categoria de despesa</label>
                    @if ($form->budget)
                        <p class="field-input bg-ink-50 text-ink-600">{{ $editing }}</p>
                    @else
                        <select id="budget-category" wire:model="form.categoryId" class="field-input" autofocus @invalid('form.categoryId')>
                            <option value="">Escolha…</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}" @disabled(in_array($category->id, $budgeted, true))>{{ $category->name }}</option>
                                @foreach ($category->children as $child)
                                    <option value="{{ $child->id }}" @disabled(in_array($child->id, $budgeted, true))>&nbsp;&nbsp;› {{ $child->name }}</option>
                                @endforeach
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-ink-500">O orçamento de uma categoria inclui as subcategorias dela.</p>
                        @error('form.categoryId') <p id="{{ \App\Support\FieldError::id('form.categoryId') }}" class="field-error">{{ $message }}</p> @enderror
                    @endif
                </div>

                <div>
                    <label for="budget-amount" class="field-label">Quanto pretende gastar em {{ $monthLabel }}</label>
                    <input id="budget-amount" type="text" inputmode="decimal" wire:model="form.amount" class="field-input tabular-nums" placeholder="0,00"
                           @if ($form->budget) autofocus @endif @invalid('form.amount')>
                    @error('form.amount') <p id="{{ \App\Support\FieldError::id('form.amount') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
