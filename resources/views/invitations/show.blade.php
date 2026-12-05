<x-layouts.app title="Convite para a família">
    <div class="mx-auto max-w-lg">
        <x-flash />

        <section class="card p-8 text-center">
            <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-7" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20v-1a4 4 0 00-4-4H7a4 4 0 00-4 4v1m18 0v-1a4 4 0 00-3-3.9M14 4.1a4 4 0 010 7.8M14 7a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
            </span>

            @if ($invitation === null)
                <h1 class="mt-4 text-xl font-semibold text-ink-900">Convite indisponível</h1>
                <p class="mt-2 text-sm text-ink-500">Este convite expirou, já foi usado ou foi cancelado. Peça um novo a quem convidou você.</p>
                <x-button :href="route('dashboard')" variant="secondary" class="mt-6">Ir para a visão geral</x-button>
            @else
                <h1 class="mt-4 text-xl font-semibold text-ink-900">Família {{ $household }}</h1>
                <p class="mt-2 text-sm text-ink-500">{{ $inviter }} convidou você como <strong class="text-ink-800">{{ mb_strtolower($invitation->role->label()) }}</strong>.</p>
                <p class="mt-1 text-sm text-ink-500">{{ $invitation->role->description() }}</p>
                <p class="mt-4 rounded-xl bg-ink-50 px-3 py-2 text-xs text-ink-500">Suas contas continuam só suas: você escolhe depois quais compartilhar.</p>

                @if ($forSomeoneElse)
                    <p role="alert" class="mt-6 rounded-xl border border-expense-100 bg-expense-50 px-4 py-3 text-sm font-medium text-expense-700">
                        Este convite foi enviado para {{ $invitation->email }}. Entre com essa conta para aceitá-lo.
                    </p>
                @elseif ($alreadyInHousehold)
                    <p role="alert" class="mt-6 rounded-xl border border-pending-100 bg-pending-50 px-4 py-3 text-sm font-medium text-pending-700">
                        Você já faz parte de uma família. Saia dela em Família antes de aceitar.
                    </p>
                @else
                    <form method="POST" action="{{ route('invitations.accept', ['token' => $token]) }}" class="mt-6">
                        @csrf
                        <x-button type="submit" class="w-full">Aceitar convite</x-button>
                    </form>
                @endif
            @endif
        </section>
    </div>
</x-layouts.app>
