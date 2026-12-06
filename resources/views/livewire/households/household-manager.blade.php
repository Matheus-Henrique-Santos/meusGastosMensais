<div>
    <x-page-header title="Família" description="Compartilhe contas com quem divide as despesas com você. Cada pessoa escolhe o que mostra." />

    <x-flash :status="$notice ?? session('status')" :error="$problem ?? session('error')" />

    @if ($household === null)
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <section class="card p-6">
                <span class="grid size-12 place-items-center rounded-2xl bg-brand-50 text-brand-600">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20v-1a4 4 0 00-4-4H7a4 4 0 00-4 4v1m18 0v-1a4 4 0 00-3-3.9M14 4.1a4 4 0 010 7.8M14 7a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
                </span>
                <h2 class="mt-4 text-lg font-semibold text-ink-900">Crie sua família</h2>
                <p class="mt-1 max-w-xl text-sm text-ink-500">Você será o responsável: convida pessoas por e-mail como membro (vê e lança nas contas compartilhadas) ou somente leitura. Nenhuma conta é compartilhada até você escolher.</p>

                <form wire:submit="createHousehold" class="mt-6 flex flex-col gap-3 sm:flex-row sm:items-start" novalidate>
                    <div class="flex-1">
                        <label for="household-name" class="field-label">Nome da família</label>
                        <input id="household-name" type="text" wire:model="name" maxlength="60" class="field-input" placeholder="Ex.: Casa da Ana e do Bruno"
                               @invalid('name')>
                        @error('name') <p id="{{ \App\Support\FieldError::id('name') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="createHousehold">Criar família</x-button>
                </form>
            </section>

            <aside class="card p-6">
                <h2 class="font-semibold text-ink-900">Recebeu um convite?</h2>
                <p class="mt-1 text-sm text-ink-500">Abra o link do e-mail estando logado com o mesmo endereço. O convite vale por 7 dias e só funciona uma vez.</p>
            </aside>
        </div>
    @else
        <section class="card mb-6 flex flex-wrap items-center justify-between gap-4 p-6">
            <div>
                <p class="text-sm font-medium text-ink-500">Família</p>
                <h2 class="text-xl font-semibold text-ink-900">{{ $household->name }}</h2>
            </div>
            <span class="rounded-full bg-brand-50 px-3 py-1 text-sm font-semibold text-brand-700">Você: {{ mb_strtolower($role->label()) }}</span>
        </section>

        <div class="grid gap-6 xl:grid-cols-2">
            <section class="card p-6" aria-labelledby="members-title">
                <h2 id="members-title" class="font-semibold text-ink-900">Pessoas</h2>
                <ul class="mt-4 divide-y divide-ink-100">
                    @foreach ($members as $member)
                        <li wire:key="member-{{ $member->id }}" class="flex flex-wrap items-center gap-3 py-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-ink-100 font-semibold text-ink-700" aria-hidden="true">{{ mb_strtoupper(mb_substr($member->user->name, 0, 1)) }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium text-ink-900">{{ $member->user->name }}{{ $member->user_id === auth()->id() ? ' (você)' : '' }}</p>
                                <p class="truncate text-sm text-ink-500">{{ $member->user->email }}</p>
                            </div>
                            @if ($role === \App\Enums\HouseholdRole::Owner && $member->role !== \App\Enums\HouseholdRole::Owner)
                                <label for="role-{{ $member->id }}" class="sr-only">Papel de {{ $member->user->name }}</label>
                                <select id="role-{{ $member->id }}" class="field-input w-auto py-1.5 text-sm" wire:change="changeRole({{ $member->id }}, $event.target.value)">
                                    @foreach ($roles as $option)
                                        <option value="{{ $option->value }}" @selected($member->role === $option)>{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                                <button type="button" wire:click="removeMember({{ $member->id }})" aria-label="Remover {{ $member->user->name }}" wire:confirm="Remover {{ $member->user->name }}? O acesso às contas da família acaba na hora."
                                        class="rounded-lg px-2 py-1 text-xs font-semibold text-expense-600 hover:bg-expense-50">Remover</button>
                            @else
                                <span @class(['rounded-full px-2.5 py-1 text-xs font-semibold',
                                    'bg-brand-50 text-brand-700' => $member->role === \App\Enums\HouseholdRole::Owner,
                                    'bg-income-50 text-income-700' => $member->role === \App\Enums\HouseholdRole::Member,
                                    'bg-ink-100 text-ink-600' => $member->role === \App\Enums\HouseholdRole::Viewer])>{{ $member->role->label() }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if ($role === \App\Enums\HouseholdRole::Owner)
                    <form wire:submit="invite" class="mt-4 rounded-2xl bg-ink-50 p-4" novalidate>
                        <h3 class="text-sm font-semibold text-ink-800">Convidar por e-mail</h3>
                        <div class="mt-3 grid gap-3 sm:grid-cols-[minmax(0,1fr)_11rem_auto] sm:items-start">
                            <div>
                                <label for="invite-email" class="sr-only">E-mail</label>
                                <input id="invite-email" type="email" wire:model="inviteEmail" class="field-input" placeholder="pessoa@exemplo.com"
                                       @invalid('inviteEmail')>
                                @error('inviteEmail') <p id="{{ \App\Support\FieldError::id('inviteEmail') }}" class="field-error">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="invite-role" class="sr-only">Papel</label>
                                <select id="invite-role" wire:model="inviteRole" class="field-input">
                                    @foreach ($roles as $option)
                                        <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="invite">Enviar convite</x-button>
                        </div>
                    </form>

                    @if ($invitations->isNotEmpty())
                        <h3 class="mt-5 text-sm font-semibold text-ink-800">Convites pendentes</h3>
                        <ul class="mt-2 space-y-2">
                            @foreach ($invitations as $invitation)
                                <li wire:key="invitation-{{ $invitation->id }}" class="flex items-center justify-between gap-3 rounded-xl border border-ink-200/70 px-3 py-2 text-sm">
                                    <span class="min-w-0 truncate text-ink-700">{{ $invitation->email }} · {{ mb_strtolower($invitation->role->label()) }} · até {{ $invitation->expires_at->format('d/m') }}</span>
                                    <button type="button" wire:click="cancelInvitation({{ $invitation->id }})" wire:confirm="Cancelar o convite para {{ $invitation->email }}? O link enviado deixa de funcionar." aria-label="Cancelar convite para {{ $invitation->email }}" class="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-ink-600 hover:bg-ink-100">Cancelar</button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </section>

            <section class="card p-6" aria-labelledby="my-accounts-title">
                <h2 id="my-accounts-title" class="font-semibold text-ink-900">Suas contas na família</h2>
                <p class="mt-1 text-sm text-ink-500">Ligue as contas que a família pode ver. As outras continuam só suas.</p>
                <ul class="mt-4 divide-y divide-ink-100">
                    @forelse ($myAccounts as $account)
                        <li wire:key="mine-{{ $account->id }}" class="flex items-center justify-between gap-3 py-3">
                            <span class="min-w-0">
                                <span class="block truncate font-medium text-ink-900">{{ $account->name }}</span>
                                <span class="text-sm text-ink-500">{{ $account->type->label() }}</span>
                            </span>
                            <button type="button" role="switch" aria-checked="{{ $account->isShared() ? 'true' : 'false' }}" aria-label="Compartilhar {{ $account->name }}"
                                    wire:click="toggleShare({{ $account->id }})"
                                    @class(['relative h-6 w-11 shrink-0 rounded-full transition focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand-200', 'bg-brand-600' => $account->isShared(), 'bg-ink-200' => ! $account->isShared()])>
                                <span @class(['absolute top-0.5 size-5 rounded-full bg-white shadow transition-all', 'left-[1.375rem]' => $account->isShared(), 'left-0.5' => ! $account->isShared()])></span>
                            </button>
                        </li>
                    @empty
                        <li class="py-3 text-sm text-ink-500">Você ainda não tem contas ativas.</li>
                    @endforelse
                </ul>
            </section>
        </div>

        <section class="card mt-6 p-6" aria-labelledby="shared-title">
            <h2 id="shared-title" class="font-semibold text-ink-900">Compartilhadas com você</h2>
            @if ($sharedWithMe->isEmpty())
                <p class="mt-2 text-sm text-ink-500">Ninguém compartilhou contas com você ainda.</p>
            @else
                <ul class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($sharedWithMe as $account)
                        <li wire:key="shared-{{ $account->id }}">
                            <a href="{{ route('households.account', $account->id) }}" class="block rounded-2xl border border-ink-200/70 p-4 transition hover:border-brand-200 hover:bg-brand-50/40">
                                <span class="block truncate font-medium text-ink-900">{{ $account->name }}</span>
                                <span class="text-sm text-ink-500">de {{ $account->user->name }}{{ $account->isArchived() ? ' · arquivada' : '' }}</span>
                                <span class="mt-2 block text-lg font-semibold tabular-nums text-ink-900">{{ ($balances[$account->id] ?? $account->opening_balance)->format() }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="mt-6 flex justify-end">
            @if ($role === \App\Enums\HouseholdRole::Owner)
                <x-button variant="ghost" class="text-expense-600 hover:bg-expense-50 hover:text-expense-700" wire:click="dissolve"
                          wire:confirm="Encerrar a família? Todas as pessoas perdem o acesso e todas as contas voltam a ser privadas.">Encerrar família</x-button>
            @else
                <x-button variant="ghost" class="text-expense-600 hover:bg-expense-50 hover:text-expense-700" wire:click="leave"
                          wire:confirm="Sair da família? Você perde o acesso às contas dela e as suas deixam de ser compartilhadas.">Sair da família</x-button>
            @endif
        </div>
    @endif
</div>
