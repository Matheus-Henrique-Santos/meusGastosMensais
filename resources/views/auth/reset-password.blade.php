<x-layouts.guest title="Nova senha">
    <h1 class="text-2xl font-semibold tracking-tight text-ink-900">Criar nova senha</h1>
    <p class="mt-2 text-sm text-ink-500">Use pelo menos 8 caracteres, com letras e números.</p>

    <form method="POST" action="{{ route('password.update') }}" class="mt-8 space-y-5" novalidate>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <x-input name="email" type="email" label="E-mail" :value="$email" autocomplete="username" required />
        <x-input name="password" type="password" label="Nova senha" autocomplete="new-password" required />
        <x-input name="password_confirmation" type="password" label="Confirme a nova senha" autocomplete="new-password" required />

        <x-button type="submit" class="w-full">Salvar nova senha</x-button>
    </form>

    <p class="mt-5 text-sm text-ink-500">O link não funciona? <a href="{{ route('password.request') }}" class="font-semibold text-brand-600 hover:text-brand-700">Pedir outro</a></p>
</x-layouts.guest>
