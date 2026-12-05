<x-layouts.guest title="Criar conta">
    <h1 class="text-2xl font-semibold tracking-tight text-ink-900">Crie a sua conta</h1>
    <p class="mt-2 text-sm text-ink-500">
        Já tem conta?
        <a href="{{ route('login') }}" class="font-semibold text-brand-600 hover:text-brand-700">Entrar</a>.
    </p>

    <form method="POST" action="{{ route('register.store') }}" class="mt-8 space-y-5" novalidate>
        @csrf

        <x-input name="name" label="Nome" autocomplete="name" autofocus required />
        <x-input name="email" type="email" label="E-mail" autocomplete="email" required />
        <x-input name="password" type="password" label="Senha" autocomplete="new-password" required />
        <p class="-mt-3 text-xs text-ink-500">Mínimo de 8 caracteres, com letras e números.</p>
        <x-input name="password_confirmation" type="password" label="Confirme a senha" autocomplete="new-password" required />

        <x-button type="submit" class="w-full">Criar conta</x-button>
    </form>
</x-layouts.guest>
