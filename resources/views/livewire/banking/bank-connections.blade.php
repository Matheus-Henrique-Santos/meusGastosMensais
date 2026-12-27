<div>
    <x-page-header title="Conexões bancárias" description="Traga os lançamentos direto do banco, sem baixar extrato. Nada é duplicado, mesmo sincronizando várias vezes.">
        <x-slot:actions>
            @foreach ($providers as $provider => $label)
                <x-button wire:click="connect('{{ $provider }}')" wire:loading.attr="disabled" wire:target="connect">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                    Conectar {{ $label }}
                </x-button>
            @endforeach
        </x-slot:actions>
    </x-page-header>

    <x-flash :status="$notice" :error="$problem" />

    @if ($connections->isEmpty())
        <section class="card flex flex-col items-center px-6 py-14 text-center">
            <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1 1M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1-1" /></svg>
            </span>
            <h2 class="mt-4 text-lg font-semibold text-ink-900">Nenhum banco conectado</h2>
            <p class="mt-2 max-w-md text-sm text-ink-500">Conecte o banco, escolha qual conta sua recebe cada conta dele e os lançamentos chegam sozinhos, já categorizados pelas suas regras. O Banco Demonstração gera movimentos fictícios para você experimentar.</p>
        </section>
    @else
        <div class="space-y-4">
            @foreach ($connections as $connection)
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
                    @if ($joins->isNotEmpty())
                        <div class="mt-4 rounded-xl border border-brand-100 bg-brand-50 p-4" data-card-joins>
                            <h3 class="text-sm font-semibold text-ink-900" id="card-joins-{{ $connection->id }}">
                                {{ $joins->count() === 1 ? '1 pagamento de fatura para confirmar' : $joins->count().' pagamentos de fatura para confirmar' }}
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
            @endforeach
        </div>
        <p class="mt-3 px-1 text-xs text-ink-500">Cada sincronização relê alguns dias antes da última para pegar lançamentos que o banco publica com atraso; o identificador do banco garante que nada entra duas vezes.</p>
    @endif

    @if ($moveOffer !== null)
        <x-modal title="Mover o que já tinha vindo?" close="keepImported">
            <p class="text-sm text-ink-700">
                {{ $moveOffer['count'] === 1 ? 'Um lançamento desta conta do banco está' : $moveOffer['count'].' lançamentos desta conta do banco estão' }}
                em <strong>{{ $moveOffer['from'] }}</strong>. Se {{ $moveOffer['count'] === 1 ? 'ele é' : 'eles são' }} de <strong>{{ $moveOffer['to'] }}</strong>,
                mova antes de sincronizar: assim nada fica nas duas contas. Categorias e edições vão junto.
            </p>
            <p class="mt-3 text-sm text-ink-700" data-keep-warning>
                Se deixar, a próxima sincronização traz {{ $moveOffer['count'] === 1 ? 'esse lançamento' : 'esses lançamentos' }} de novo, agora para <strong>{{ $moveOffer['to'] }}</strong>, e {{ $moveOffer['count'] === 1 ? 'ele fica' : 'eles ficam' }} nas duas contas.
            </p>
            <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <x-button variant="secondary" wire:click="keepImported">Deixar em {{ $moveOffer['from'] }}</x-button>
                <x-button wire:click="moveImported" wire:loading.attr="disabled" wire:target="moveImported" autofocus>Mover para {{ $moveOffer['to'] }}</x-button>
            </div>
        </x-modal>
    @endif
</div>
