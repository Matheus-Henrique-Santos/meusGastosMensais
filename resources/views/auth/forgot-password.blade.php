<x-layouts.guest title="Esqueci minha senha">
    <h1 class="text-2xl font-semibold tracking-tight text-ink-900">Esqueci minha senha</h1>
    <p class="mt-2 text-sm text-ink-500">Informe o e-mail da sua conta e enviamos um link para você criar uma nova senha.</p>

    <form method="POST" action="{{ route('password.email') }}" class="mt-8 space-y-5" novalidate>
        <x-flash />
        @csrf

        <x-input name="email" type="email" label="E-mail" autocomplete="username" required />

        <x-button type="submit" class="w-full">Enviar link</x-button>
    </form>

    @guest
        <p class="mt-5 text-sm text-ink-500">Lembrou? <a href="{{ route('login') }}" class="font-semibold text-brand-600 hover:text-brand-700">Entrar</a></p>
    @endguest
</x-layouts.guest>
