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

    @if ($connections->isEmpty() && $closed->isEmpty())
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
                @include('livewire.banking.connection')
            @endforeach
        </div>

        @if ($closed->isNotEmpty())
            {{-- wire:ignore.self keeps it open while the person removes one after another. --}}
            <details wire:ignore.self @class(['group', 'mt-4' => $connections->isNotEmpty()]) data-closed-connections>
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-xl px-1 text-sm font-semibold text-ink-700 hover:text-ink-900 [&::-webkit-details-marker]:hidden">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-4 transition group-open:rotate-90" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6" /></svg>
                    {{ $closed->count() === 1 ? '1 conexão encerrada' : $closed->count().' conexões encerradas' }}
                </summary>
                <p class="mt-1 px-1 text-sm text-ink-500">Não sincronizam mais. O que trouxeram continua nas suas contas, mesmo depois de removidas da lista.</p>
                <div class="mt-3 space-y-3">
                    @foreach ($closed as $connection)
                        @include('livewire.banking.connection')
                    @endforeach
                </div>
            </details>
        @endif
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
