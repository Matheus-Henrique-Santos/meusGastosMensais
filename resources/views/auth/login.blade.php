<x-layouts.guest title="Entrar">
    <h1 class="text-2xl font-semibold tracking-tight text-ink-900">Bem-vindo de volta</h1>
    <p class="mt-2 text-sm text-ink-500">
        Ainda não tem conta?
        <a href="{{ route('register') }}" class="font-semibold text-brand-600 hover:text-brand-700">Crie a sua grátis</a>.
    </p>

    <form method="POST" action="{{ route('login.store') }}" class="mt-8 space-y-5" novalidate>
        <x-flash />

        @csrf

        <x-input name="login" label="E-mail ou usuário" autocomplete="username" autocapitalize="none" spellcheck="false" autofocus required />
        <x-input name="password" type="password" label="Senha" autocomplete="current-password" required />

        <label class="flex items-center gap-2 text-sm text-ink-600">
            <input type="checkbox" name="remember" value="1" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-200" @checked(old('remember'))>
            Manter conectado neste dispositivo
        </label>

        <x-button type="submit" class="w-full">Entrar</x-button>
    </form>

    <p class="mt-5 text-sm"><a href="{{ route('password.request') }}" class="font-semibold text-brand-600 hover:text-brand-700">Esqueci minha senha</a></p>
</x-layouts.guest>
