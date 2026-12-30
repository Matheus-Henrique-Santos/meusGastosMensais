<section wire:key="connection-{{ $connection->id }}" @class(['card p-5', 'bg-ink-50 shadow-none' => $connection->status === \App\Enums\ConnectionStatus::Disconnected])>
    <div class="flex flex-wrap items-start gap-3">
        <div class="min-w-0 flex-1">
            <h2 class="font-semibold text-ink-900">{{ $banking->label($connection->provider) }}</h2>
            <p class="mt-0.5 text-sm text-ink-500">
                <span @class([
                    'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold',
                    'bg-income-50 text-income-700' => $connection->status === \App\Enums\ConnectionStatus::Active,
                    'bg-expense-50 text-expense-700' => $connection->status === \App\Enums\ConnectionStatus::Failing,
                    'bg-ink-100 text-ink-600' => $connection->status === \App\Enums\ConnectionStatus::Disconnected,
                ])>{{ $connection->status->label() }}</span>
                · {{ $connection->last_synced_at ? 'Sincronizado em '.$connection->last_synced_at->format('d/m/Y H:i') : 'Ainda não sincronizado' }}
            </p>
            @if ($connection->status === \App\Enums\ConnectionStatus::Failing && $connection->last_error)
                <p class="mt-2 text-sm text-expense-700">{{ $connection->last_error }}</p>
            @endif
        </div>
        @if ($connection->status->syncs())
            <div class="flex shrink-0 gap-2">
                <x-button variant="secondary" wire:click="sync({{ $connection->id }})" aria-label="Sincronizar agora {{ $banking->label($connection->provider) }}" wire:loading.attr="disabled" wire:target="sync({{ $connection->id }})"
                          :disabled="$connection->links->whereNotNull('account_id')->isEmpty()">
                    Sincronizar agora
                </x-button>
                <x-button variant="ghost" wire:click="disconnect({{ $connection->id }})" aria-label="Desconectar {{ $banking->label($connection->provider) }}"
                          wire:confirm="Encerrar esta conexão? Os lançamentos já importados continuam nas suas contas.">
                    Desconectar
                </x-button>
            </div>
        @elseif ($cardJoins->has($connection->id))
            <p class="text-sm text-ink-600 sm:max-w-60" data-archive-blocked>Confirme os pagamentos abaixo para poder remover esta conexão da lista.</p>
        @else
            <x-button variant="ghost" class="shrink-0" wire:click="archive({{ $connection->id }})" aria-label="Remover da lista {{ $banking->label($connection->provider) }}"
                      wire:loading.attr="disabled" wire:target="archive({{ $connection->id }})"
                      wire:confirm="Remover esta conexão da lista? Os lançamentos que vieram dela continuam nas suas contas.">
                Remover da lista
            </x-button>
        @endif
    </div>

    @if ($connection->status->syncs())
        <ul class="mt-4 divide-y divide-ink-100 rounded-xl border border-ink-100">
            @foreach ($connection->links as $link)
                <li wire:key="link-{{ $link->id }}" class="flex flex-wrap items-center gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-ink-900">{{ $link->name }}</p>
                        <p class="text-xs text-ink-500 tabular-nums">{{ $link->mask }}{{ $link->synced_through ? ' · lido até '.$link->synced_through->format('d/m/Y') : '' }}</p>
                    </div>
                    <label for="link-{{ $link->id }}" class="sr-only">Conta que recebe {{ $link->name }}</label>
                    <select id="link-{{ $link->id }}" class="field-input w-full sm:w-64"
                            wire:change="link({{ $link->id }}, $event.target.value)">
                        <option value="">Não sincronizar</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected($link->account_id === $account->id)>{{ $account->name }}</option>
                        @endforeach
                    </select>
                </li>
            @endforeach
        </ul>
    @endif

    @php($joins = $cardJoins->get($connection->id, collect()))
    @php($payments = $joins->unique('credit_id')->count())
    @if ($joins->isNotEmpty())
        <div class="mt-4 rounded-xl border border-brand-100 bg-brand-50 p-4" data-card-joins>
            <h3 class="text-sm font-semibold text-ink-900" id="card-joins-{{ $connection->id }}">
                {{ $payments === 1 ? '1 pagamento de fatura para confirmar' : $payments.' pagamentos de fatura para confirmar' }}
            </h3>
            <p class="mt-1 text-sm text-ink-700">A sincronização achou um pagamento de fatura no cartão e, na conta, uma despesa do mesmo valor. Se for o mesmo dinheiro, junte: vira uma transferência para o cartão e deixa de contar como despesa. Nada muda até você escolher.</p>
            <ul role="list" aria-labelledby="card-joins-{{ $connection->id }}" class="mt-3 divide-y divide-brand-100">
                @foreach ($joins as $join)
                    <li wire:key="card-join-{{ $join->id }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center">
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-ink-900">
                                <span class="tabular-nums">{{ $join->credit->amount->format() }}</span> pagos em {{ $join->credit->account->name }} em {{ $join->credit->occurred_on->format('d/m/Y') }}
                            </p>
                            <p class="mt-0.5 break-words text-ink-600">
                                Despesa “{{ $join->expense->description }}” de {{ $join->expense->account->name }} em {{ $join->expense->occurred_on->format('d/m/Y') }}{{ $join->expense->category ? ', em '.$join->expense->category->name : '' }}
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-col-reverse gap-2 sm:flex-row">
                            <x-button variant="secondary" wire:click="keepCardPaymentApart({{ $join->id }})" wire:loading.attr="disabled" wire:target="keepCardPaymentApart({{ $join->id }}), joinCardPayment({{ $join->id }})"
                                      aria-label="Deixar separados o pagamento de {{ $join->credit->amount->format() }} e a despesa {{ $join->expense->description }}">
                                Deixar separados
                            </x-button>
                            <x-button wire:click="joinCardPayment({{ $join->id }})" wire:loading.attr="disabled" wire:target="keepCardPaymentApart({{ $join->id }}), joinCardPayment({{ $join->id }})"
                                      aria-label="Juntar o pagamento de {{ $join->credit->amount->format() }} com a despesa {{ $join->expense->description }}">
                                Juntar
                            </x-button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
