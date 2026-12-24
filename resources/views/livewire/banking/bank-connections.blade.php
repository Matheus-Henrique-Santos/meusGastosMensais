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
