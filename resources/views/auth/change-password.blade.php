<x-layouts.app title="Trocar senha">
    <x-page-header title="Trocar senha" description="Ao trocar, os outros aparelhos em que você entrou são desconectados." />

    <section class="card max-w-lg p-6">
        <form method="POST" action="{{ route('account.password.update') }}" class="space-y-5" novalidate>
            @csrf
            @method('PUT')
            {{-- Tells password managers which account the new password belongs to. --}}
            <input type="text" name="username" value="{{ auth()->user()?->email }}" autocomplete="username" hidden>

            <x-input name="current_password" type="password" label="Senha atual" autocomplete="current-password" required />
            <x-input name="password" type="password" label="Nova senha" autocomplete="new-password" required />
            <x-input name="password_confirmation" type="password" label="Confirme a nova senha" autocomplete="new-password" required />
            <p class="text-xs text-ink-500">Pelo menos 8 caracteres, com letras e números.</p>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <a href="{{ route('password.request') }}" class="text-sm font-semibold text-brand-700 hover:underline">Esqueci minha senha atual</a>
                <x-button type="submit">Trocar senha</x-button>
            </div>
        </form>
    </section>
</x-layouts.app>
