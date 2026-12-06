<div>
    <x-page-header title="Metas de economia" description="Quanto falta, até quando e quanto guardar por mês para chegar lá.">
        <x-slot:actions>
            <x-button wire:click="create">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                Nova meta
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($goals->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9 9 0 100-18 9 9 0 000 18zm0-4a5 5 0 100-10 5 5 0 000 10zm0-4a1 1 0 100-2 1 1 0 000 2z" /></svg>
            </span>
            <h2 class="mt-4 text-lg font-semibold text-ink-900">Nenhuma meta ainda</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">Viagem, reserva de emergência, entrada do apartamento… Ligue a meta a uma conta (a poupança, por exemplo) e cada transferência para ela já conta; ou registre os aportes aqui.</p>
            <x-button wire:click="create" class="mt-6">Criar a primeira meta</x-button>
        </section>
    @else
        <ul class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($goals as $status)
                @php($goal = $status->goal)
                <li wire:key="goal-{{ $goal->id }}" class="card flex flex-col p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="truncate font-semibold text-ink-900">{{ $goal->name }}</h2>
                            <p class="mt-0.5 text-sm text-ink-500">
                                {{ $goal->account ? 'Saldo de '.$goal->account->name : 'Aportes registrados' }}
                                {{ $goal->due_on ? '· até '.$goal->due_on->format('d/m/Y') : '' }}
                            </p>
                        </div>
                        @if ($status->achieved())
                            <span class="shrink-0 rounded-full bg-income-50 px-2.5 py-1 text-xs font-semibold text-income-700">Concluída</span>
                        @elseif ($status->overdue())
                            <span class="shrink-0 rounded-full bg-expense-50 px-2.5 py-1 text-xs font-semibold text-expense-700">Prazo vencido</span>
                        @endif
                    </div>

                    <p class="mt-4 text-2xl font-semibold tracking-tight text-ink-900 tabular-nums">{{ $status->saved->format() }}</p>
                    <p class="text-sm text-ink-500 tabular-nums">de {{ $goal->target->format() }} · {{ number_format($status->share() * 100, 0) }}%</p>

                    <div class="mt-3 h-2.5 rounded-full bg-ink-100" role="progressbar" aria-label="Progresso de {{ $goal->name }}"
                         aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($status->share() * 100) }}">
                        <div @class(['h-2.5 rounded-full', 'bg-income-500' => $status->achieved(), 'bg-brand-600' => ! $status->achieved()]) style="width: {{ max(2, round($status->share() * 100, 1)) }}%"></div>
                    </div>

                    @if ($status->monthly())
                        <p class="mt-3 rounded-xl bg-brand-50 px-3 py-2 text-sm text-brand-800">
                            Guarde <strong class="tabular-nums">{{ $status->monthly()->format() }}</strong> por mês
                            {{ $status->monthsLeft() === 1 ? 'neste mês' : 'pelos próximos '.$status->monthsLeft().' meses' }} para chegar lá.
                        </p>
                    @elseif (! $status->achieved())
                        <p class="mt-3 text-sm text-ink-500">Faltam <span class="tabular-nums">{{ $status->missing()->format() }}</span>.</p>
                    @endif

                    <div class="mt-auto flex flex-wrap gap-1 pt-4">
                        @if ($goal->account_id === null)
                            <button type="button" wire:click="startContribution({{ $goal->id }})" aria-label="Registrar aporte {{ $goal->name }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-brand-700 hover:bg-brand-50">Registrar aporte</button>
                        @endif
                        <button type="button" wire:click="edit({{ $goal->id }})" aria-label="Editar {{ $goal->name }}" class="rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Editar</button>
                        <button type="button" wire:click="delete({{ $goal->id }})" aria-label="Excluir {{ $goal->name }}" wire:confirm="Excluir esta meta? O dinheiro nas suas contas não muda."
                                class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Excluir</button>
                    </div>

                    @if ($contributingTo === $goal->id)
                        <form wire:submit="contribute" class="mt-3 flex items-start gap-2" novalidate>
                            <div class="flex-1">
                                <label for="contribution-{{ $goal->id }}" class="sr-only">Valor do aporte</label>
                                <input id="contribution-{{ $goal->id }}" type="text" inputmode="decimal" wire:model="contribution" class="field-input tabular-nums" placeholder="Ex.: 200,00 ou -50,00" autofocus
                                       @invalid('contribution')>
                                @error('contribution') <p id="{{ \App\Support\FieldError::id('contribution') }}" class="field-error">{{ $message }}</p> @enderror
                            </div>
                            <x-button type="submit">Salvar</x-button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($showModal)
        <x-modal :title="$form->goal ? 'Editar meta' : 'Nova meta'">
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <label for="goal-name" class="field-label">Nome</label>
                    <input id="goal-name" type="text" wire:model="form.name" class="field-input" maxlength="80" autofocus placeholder="Ex.: Viagem de férias"
                           @invalid('form.name')>
                    @error('form.name') <p id="{{ \App\Support\FieldError::id('form.name') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="goal-target" class="field-label">Quanto quer juntar</label>
                        <input id="goal-target" type="text" inputmode="decimal" wire:model="form.target" class="field-input tabular-nums" placeholder="0,00"
                               @invalid('form.target')>
                        @error('form.target') <p id="{{ \App\Support\FieldError::id('form.target') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="goal-due" class="field-label">Até quando</label>
                        <input id="goal-due" type="date" wire:model="form.dueOn" class="field-input" @invalid('form.dueOn')>
                        @error('form.dueOn') <p id="{{ \App\Support\FieldError::id('form.dueOn') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label for="goal-account" class="field-label">Onde o dinheiro fica</label>
                    <select id="goal-account" wire:model="form.accountId" class="field-input" @invalid('form.accountId')>
                        <option value="">Registrar aportes à mão</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} (o saldo dela é o progresso)</option>
                        @endforeach
                    </select>
                    @error('form.accountId') <p id="{{ \App\Support\FieldError::id('form.accountId') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button variant="secondary" wire:click="closeModal">Cancelar</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
