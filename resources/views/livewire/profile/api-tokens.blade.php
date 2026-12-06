<div>
    <x-page-header title="Tokens de API" description="Acesse seus dados por scripts, planilhas e outros apps. Cada token só faz o que você permitir." />

    <x-flash :status="$notice" :error="$problem" />

    @if ($plainToken)
        <section class="card mb-6 border-brand-200 bg-brand-50/60 p-5" role="alert">
            <h2 class="font-semibold text-brand-800">Seu novo token</h2>
            <p class="mt-1 text-sm text-brand-800">Envie no cabeçalho <code class="rounded bg-white px-1.5 py-0.5 text-xs">Authorization: Bearer &lt;token&gt;</code> das chamadas a <code class="rounded bg-white px-1.5 py-0.5 text-xs">/api/v1</code>. Ele não aparece de novo.</p>
            <div class="mt-3 flex flex-col gap-2 sm:flex-row" x-data="{ copied: false }">
                <code class="block flex-1 overflow-x-auto rounded-xl border border-brand-200 bg-white px-3 py-2.5 font-mono text-sm text-ink-900" x-ref="secret">{{ $plainToken }}</code>
                <x-button variant="secondary" x-on:click="navigator.clipboard.writeText($refs.secret.textContent.trim()); copied = true">
                    <span x-text="copied ? 'Copiado!' : 'Copiar'">Copiar</span>
                </x-button>
                <x-button variant="ghost" wire:click="dismissToken">Já guardei</x-button>
            </div>
        </section>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <section class="card overflow-hidden" aria-labelledby="tokens-title">
            <h2 id="tokens-title" class="border-b border-ink-100 px-5 py-4 font-semibold text-ink-900">Tokens ativos</h2>
            @if ($tokens->isEmpty())
                <p class="px-5 py-10 text-center text-sm text-ink-500">Nenhum token ainda. A documentação da API fica em <code class="text-xs">docs/openapi.json</code> no repositório.</p>
            @else
                <ul class="divide-y divide-ink-100">
                    @foreach ($tokens as $token)
                        <li wire:key="token-{{ $token->id }}" class="flex flex-wrap items-start gap-3 px-5 py-4">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-ink-900">{{ $token->name }}</p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    @foreach ($token->abilities ?? [] as $ability)
                                        <span class="rounded-full bg-ink-100 px-2 py-0.5 text-xs font-medium text-ink-700">{{ \App\Enums\ApiAbility::tryFrom($ability)?->label() ?? $ability }}</span>
                                    @endforeach
                                </div>
                                <p class="mt-1.5 text-xs text-ink-500">
                                    Último uso: {{ $token->last_used_at?->format('d/m/Y H:i') ?? 'nunca' }} ·
                                    @if ($token->expires_at === null)
                                        não expira
                                    @elseif ($token->expires_at->isPast())
                                        <span class="font-medium text-expense-600">expirou em {{ $token->expires_at->format('d/m/Y') }}</span>
                                    @else
                                        vale até {{ $token->expires_at->format('d/m/Y') }}
                                    @endif
                                </p>
                            </div>
                            <button type="button" wire:click="revoke({{ $token->id }})" aria-label="Revogar {{ $token->name }}" wire:confirm="Revogar o token {{ $token->name }}? O que usa ele para de funcionar na hora."
                                    class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Revogar</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card h-fit p-6" aria-labelledby="new-token-title">
            <h2 id="new-token-title" class="font-semibold text-ink-900">Novo token</h2>
            <form wire:submit="create" class="mt-4 space-y-4" novalidate>
                <div>
                    <label for="token-name" class="field-label">Nome</label>
                    <input id="token-name" type="text" wire:model="name" maxlength="60" class="field-input" placeholder="Ex.: Planilha de gastos"
                           @invalid('name')>
                    @error('name') <p id="{{ \App\Support\FieldError::id('name') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <fieldset>
                    <legend class="field-label">Permissões</legend>
                    <div role="group" aria-label="Permissões" class="space-y-2" @invalid('abilities')>
                        @foreach ($options as $option)
                            <label class="flex items-center gap-2 text-sm text-ink-700">
                                <input type="checkbox" wire:model="abilities" value="{{ $option->value }}" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-500">
                                {{ $option->label() }} <code class="text-xs text-ink-500">{{ $option->value }}</code>
                            </label>
                        @endforeach
                    </div>
                    @error('abilities') <p id="{{ \App\Support\FieldError::id('abilities') }}" class="field-error">{{ $message }}</p> @enderror
                    @error('abilities.*') <p id="{{ \App\Support\FieldError::id('abilities.*') }}" class="field-error">{{ $message }}</p> @enderror
                </fieldset>

                <div>
                    <label for="token-expiry" class="field-label">Validade</label>
                    <select @invalid('expiresInDays') id="token-expiry" wire:model="expiresInDays" class="field-input">
                        @foreach ($expiries as $days)
                            <option value="{{ $days }}">{{ $days }} dias</option>
                        @endforeach
                        <option value="">Sem validade</option>
                    </select>
                    @error('expiresInDays') <p id="{{ \App\Support\FieldError::id('expiresInDays') }}" class="field-error">{{ $message }}</p> @enderror
                </div>

                <x-button type="submit" class="w-full" wire:loading.attr="disabled" wire:target="create">Criar token</x-button>
            </form>
        </section>
    </div>
</div>
