<div>
    <x-page-header title="Categorias" description="Organize receitas e despesas. Subcategorias detalham uma categoria principal.">
        <x-slot:actions>
            <x-button wire:click="create('expense')">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Nova categoria
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    <div class="grid gap-6 lg:grid-cols-2">
        @foreach ($groups as $group)
            @php($isExpense = $group['kind'] === \App\Enums\CategoryKind::Expense)
            <section class="card p-5" aria-labelledby="group-{{ $group['kind']->value }}">
                <div class="flex items-center justify-between">
                    <h2 id="group-{{ $group['kind']->value }}" class="flex items-center gap-2 font-semibold text-ink-900">
                        <span @class(['size-2.5 rounded-full', 'bg-expense-500' => $isExpense, 'bg-income-500' => ! $isExpense])></span>
                        {{ $group['kind']->pluralLabel() }}
                    </h2>
                    <x-button variant="ghost" wire:click="create('{{ $group['kind']->value }}')">Adicionar</x-button>
                </div>

                @if ($group['parents']->isEmpty())
                    <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">Nenhuma categoria de {{ mb_strtolower($group['kind']->label()) }}.</p>
                @else
                    <ul class="mt-4 space-y-2">
                        @foreach ($group['parents'] as $parent)
                            <li wire:key="category-{{ $parent->id }}" class="rounded-2xl border border-ink-100 p-3">
                                <div class="group flex items-center gap-2">
                                    <span class="flex-1 font-medium text-ink-800">{{ $parent->name }}</span>
                                    <button type="button" wire:click="create('{{ $parent->kind->value }}', {{ $parent->id }})" class="rounded-lg px-2 py-1 text-xs font-semibold text-brand-600 hover:bg-brand-50">+ Sub</button>
                                    <button type="button" wire:click="edit({{ $parent->id }})" aria-label="Editar {{ $parent->name }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                                    <button type="button" wire:click="delete({{ $parent->id }})" aria-label="Excluir {{ $parent->name }}" wire:confirm="Excluir a categoria {{ $parent->name }}?" class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                                </div>

                                @if ($parent->children->isNotEmpty())
                                    <ul class="mt-2 space-y-1 border-l-2 border-ink-100 pl-3">
                                        @foreach ($parent->children as $child)
                                            <li wire:key="category-{{ $child->id }}" class="flex items-center gap-2 text-sm">
                                                <span class="flex-1 text-ink-600">{{ $child->name }}</span>
                                                <button type="button" wire:click="edit({{ $child->id }})" aria-label="Editar {{ $child->name }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                                                <button type="button" wire:click="delete({{ $child->id }})" aria-label="Excluir {{ $child->name }}" wire:confirm="Excluir a subcategoria {{ $child->name }}?" class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>

    @if ($showModal)
        <x-modal :title="$form->category ? 'Editar categoria' : 'Nova categoria'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <label for="category-name" class="field-label">Nome</label>
                    <input id="category-name" type="text" wire:model="form.name" class="field-input" maxlength="60" autofocus
                           @invalid('form.name')>
                    @error('form.name') <p id="{{ \App\Support\FieldError::id('form.name') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="category-parent" class="field-label">Dentro de</label>
                    <select id="category-parent" wire:model.live="form.parentId" class="field-input" @disabled($editingHasChildren)
                            @invalid('form.parentId')>
                        <option value="">Nenhuma — é uma categoria principal</option>
                        @foreach ($kinds as $kind)
                            <optgroup label="{{ $kind->pluralLabel() }}">
                                @foreach ($parentOptions->where('kind', $kind) as $option)
                                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @if ($editingHasChildren)
                        <p class="mt-1.5 text-xs text-ink-500">Esta categoria tem subcategorias, então continua sendo principal.</p>
                    @endif
                    @error('form.parentId') <p id="{{ \App\Support\FieldError::id('form.parentId') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <fieldset @disabled($form->parentId !== '' || $editingHasChildren)>
                    <legend class="field-label">Tipo</legend>
                    <div role="radiogroup" aria-label="Tipo" class="grid grid-cols-2 gap-2" @invalid('form.kind')>
                        @foreach ($kinds as $kind)
                            <label @class([
                                'flex cursor-pointer items-center justify-center rounded-xl border px-3 py-2.5 text-sm font-semibold transition has-disabled:cursor-not-allowed has-disabled:opacity-60 has-focus-visible:ring-2 has-focus-visible:ring-brand-500 has-focus-visible:ring-offset-1',
                                'border-brand-500 bg-brand-50 text-brand-700' => $form->kind === $kind->value,
                                'border-ink-200 text-ink-600 hover:bg-ink-50' => $form->kind !== $kind->value,
                            ])>
                                <input type="radio" wire:model.live="form.kind" value="{{ $kind->value }}" class="sr-only">
                                {{ $kind->label() }}
                            </label>
                        @endforeach
                    </div>
                    @if ($form->parentId !== '')
                        <p class="mt-1.5 text-xs text-ink-500">Subcategorias seguem o tipo da categoria principal.</p>
                    @endif
                    @error('form.kind') <p id="{{ \App\Support\FieldError::id('form.kind') }}" class="field-error">{{ $message }}</p> @enderror
                </fieldset>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
