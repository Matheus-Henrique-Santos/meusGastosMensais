<div>
    <x-page-header title="Importar extrato" description="Traga o extrato do banco em OFX ou CSV. Nada é gravado antes da sua confirmação, e lançamentos repetidos são ignorados." />

    <x-flash :status="$notice" :error="$problem" />

    {{-- Steps --}}
    @php
        $steps = ['upload' => 'Arquivo', 'mapping' => 'Colunas', 'preview' => 'Conferência'];
        $order = array_keys($steps);
    @endphp
    <ol class="mb-6 flex flex-wrap items-center gap-2 text-sm" aria-label="Etapas">
        @foreach ($steps as $key => $label)
            @continue($key === 'mapping' && $format === 'ofx')
            @php($state = array_search($key, $order) <=> array_search($step, $order))
            <li @class([
                'flex items-center gap-2 rounded-full px-3 py-1 font-medium',
                'bg-brand-600 text-white' => $state === 0,
                'bg-brand-50 text-brand-700' => $state < 0,
                'bg-ink-100 text-ink-500' => $state > 0,
            ]) @if ($state === 0) aria-current="step" @endif>{{ $label }}</li>
        @endforeach
    </ol>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="card p-6">
            @if ($step === 'upload' || $step === 'mapping')
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <label for="import-account" class="field-label">Conta do extrato</label>
                        <select id="import-account" wire:model="accountId" class="field-input" @invalid('accountId')>
                            <option value="">Escolha…</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                        @error('accountId') <p id="{{ \App\Support\FieldError::id('accountId') }}" class="field-error">{{ $message }}</p> @enderror
                        @if ($accounts->isEmpty())
                            <p class="mt-2 text-sm text-ink-500">Você ainda não tem contas ativas. <a href="{{ route('accounts.index') }}" class="font-semibold text-brand-700 hover:underline">Cadastre uma conta</a>.</p>
                        @endif
                    </div>

                    <div>
                        <label for="import-file" class="field-label">Arquivo (.ofx ou .csv, até 2 MB)</label>
                        <input id="import-file" type="file" wire:model="file" accept=".ofx,.csv,.txt"
                               class="block w-full text-sm text-ink-600 file:mr-3 file:rounded-xl file:border-0 file:bg-brand-50 file:px-4 file:py-2.5 file:text-sm file:font-semibold file:text-brand-700 hover:file:bg-brand-100"
                               @invalid('file')>
                        <p wire:loading wire:target="file" class="mt-2 text-sm text-ink-500">Enviando…</p>
                        @error('file') <p id="{{ \App\Support\FieldError::id('file') }}" class="field-error">{{ $message }}</p> @enderror
                    </div>
                </div>
            @endif

            @if ($step === 'upload' && $format === 'ofx')
                <div class="mt-6 flex items-center justify-between gap-3 rounded-2xl bg-brand-50 px-4 py-3 text-sm text-brand-800">
                    <span>Extrato OFX reconhecido. Os lançamentos já têm identificador do banco.</span>
                    <x-button wire:click="analyze" wire:loading.attr="disabled" wire:target="analyze">Conferir lançamentos</x-button>
                </div>
            @endif

            @if ($step === 'mapping')
                <div class="mt-8">
                    <h2 class="text-base font-semibold text-ink-900">Quais colunas usar?</h2>
                    <p class="mt-1 text-sm text-ink-500">Valores negativos são despesas e positivos são receitas. Aceitamos "-1.234,56", "1234.56" e "(80,00)".</p>

                    <div class="mt-4 grid gap-4 sm:grid-cols-3">
                        @foreach (['dateColumn' => 'Data', 'descriptionColumn' => 'Descrição', 'amountColumn' => 'Valor'] as $property => $label)
                            <div>
                                <label for="import-{{ $property }}" class="field-label">{{ $label }}</label>
                                <select id="import-{{ $property }}" wire:model="{{ $property }}" class="field-input" @invalid($property)>
                                    <option value="">Escolha…</option>
                                    @foreach ($columns as $index => $column)
                                        <option value="{{ $index }}">{{ $column }}</option>
                                    @endforeach
                                </select>
                                @error($property) <p id="{{ \App\Support\FieldError::id($property) }}" class="field-error">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>

                    <label class="mt-4 flex items-center gap-2 text-sm text-ink-700">
                        <input type="checkbox" wire:model.live="hasHeader" class="size-4 rounded border-ink-300 text-brand-600 focus:ring-brand-200">
                        A primeira linha é o cabeçalho
                    </label>

                    <div class="mt-5 overflow-x-auto rounded-2xl border border-ink-100">
                        <table class="w-full text-left text-sm">
                            <caption class="sr-only">Primeiras linhas do arquivo</caption>
                            <tbody class="divide-y divide-ink-100">
                                @foreach ($sample as $i => $row)
                                    <tr @class(['bg-ink-50 font-semibold text-ink-700' => $i === 0 && $hasHeader, 'text-ink-600' => ! ($i === 0 && $hasHeader)])>
                                        @foreach ($row as $cell)
                                            <td class="max-w-56 truncate px-3 py-2">{{ $cell }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-6 flex justify-end gap-2">
                        <x-button variant="secondary" wire:click="restart">Recomeçar</x-button>
                        <x-button wire:click="analyze" wire:loading.attr="disabled" wire:target="analyze">Conferir lançamentos</x-button>
                    </div>
                </div>
            @endif

            @if ($step === 'preview')
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="text-base font-semibold text-ink-900">Confira antes de importar</h2>
                        @if ($newCount === 0)
                            <p class="mt-1 text-sm text-ink-500" data-nothing-new>
                                Tudo já foi importado: nenhum lançamento novo neste arquivo.
                                @if (count($rows) > 0)
                                    {{ count($rows) === 1 ? 'A linha já existe' : 'As '.count($rows).' linhas já existem' }} na conta ou não têm valor.
                                @endif
                            </p>
                        @else
                            <p class="mt-1 text-sm text-ink-500">
                                {{ $newCount }} {{ $newCount === 1 ? 'lançamento novo' : 'lançamentos novos' }} somando
                                <span @class(['font-semibold tabular-nums', 'text-expense-600' => $newTotal->isNegative(), 'text-income-600' => ! $newTotal->isNegative()])>{{ $newTotal->format() }}</span>.
                                @if ($paymentsCount > 0)
                                    <span data-payments-count>{{ $paymentsCount === 1 ? '1 é pagamento de fatura' : $paymentsCount.' são pagamento de fatura' }} e {{ $paymentsCount === 1 ? 'entra' : 'entram' }} como transferência.</span>
                                @endif
                                @if (count($rows) > $newCount)
                                    {{ count($rows) - $newCount }} {{ count($rows) - $newCount === 1 ? 'será ignorado' : 'serão ignorados' }}: já na conta, excluídos por você ou sem valor.
                                @endif
                            </p>
                        @endif
                        @if (array_filter($rows, fn (array $row): bool => $row['card'] !== null && $row['joins'] === null) !== [])
                            <p class="mt-1 text-sm text-ink-500">Pagamento de fatura entra como transferência para o cartão: as compras já contam como despesa lá.</p>
                        @endif
                        @if (array_filter(array_column($rows, 'joins')) !== [])
                            <p id="import-join-help" class="mt-1 max-w-prose text-sm text-ink-500">
                                @if (array_filter(array_column(array_filter(array_column($rows, 'joins')), 'credit')) !== [])
                                    Os pagamentos marcados juntam com o pagamento que já veio no extrato do cartão: os dois viram uma transferência para o cartão e deixam de contar como despesa. Para desfazer, abra o lançamento em Lançamentos. Desmarque o que não foi pagamento desta fatura: entra como despesa, e o cartão fica como está.
                                @else
                                    Os pagamentos marcados juntam com a despesa que já veio no extrato do banco: os dois viram uma transferência para o cartão, e a categoria da despesa fica guardada para voltar se você desfizer em Lançamentos. Desmarque o que não foi pagamento desta fatura.
                                @endif
                            </p>
                        @endif
                        @if (in_array(true, array_column($rows, 'dismissed'), true))
                            <p class="mt-1 text-sm text-ink-500">O que você excluiu antes não volta com o arquivo. Se mudou de ideia, lance à mão em Lançamentos.</p>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        <x-button variant="secondary" wire:click="back">Voltar</x-button>
                        <x-button wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm" :disabled="$newCount === 0">
                            Importar {{ $newCount }}
                        </x-button>
                    </div>
                </div>
                @error('file') <p id="{{ \App\Support\FieldError::id('file') }}" class="field-error mt-3">{{ $message }}</p> @enderror
                @error('accountId') <p id="{{ \App\Support\FieldError::id('accountId') }}" class="field-error mt-3">{{ $message }}</p> @enderror

                <ul class="mt-5 max-h-[32rem] divide-y divide-ink-100 overflow-y-auto rounded-2xl border border-ink-100">
                    @foreach ($rows as $i => $row)
                        <li wire:key="row-{{ $i }}" @class(['flex items-center gap-3 px-4 py-2.5 text-sm', 'bg-ink-50' => $row['duplicate']])>
                            <span class="w-20 shrink-0 text-ink-500 tabular-nums">{{ \Carbon\CarbonImmutable::parse($row['date'])->format('d/m/Y') }}</span>
                            {{-- On a phone the tag goes under the description, so neither gets squeezed out. --}}
                            <span class="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
                                <span @class(['min-w-0 truncate sm:flex-1', $row['duplicate'] ? 'text-ink-500' : 'text-ink-800'])>{{ $row['description'] }}</span>
                                @if ($row['duplicate'])
                                    <span class="self-start shrink-0 rounded-full bg-ink-100 px-2 py-0.5 text-xs font-semibold text-ink-600 sm:self-auto">{{ match (true) { $row['dismissed'] => 'Excluído por você', $row['recorded'] => 'Já lançado', default => 'Já importado' } }}</span>
                                @elseif ($row['joins'])
                                    <label class="flex items-start gap-2 self-start text-xs font-semibold text-brand-700 sm:max-w-64 sm:shrink-0 sm:self-auto" data-join>
                                        <input type="checkbox" wire:model.live="join" value="{{ $row['key'] }}" aria-describedby="import-join-help" class="mt-0.5 size-4 shrink-0 rounded border-ink-300 text-brand-600 focus:ring-brand-200">
                                        @if ($row['joins']['credit'])
                                            <span>Juntar com o pagamento já no extrato de {{ $row['joins']['account'] }}</span>
                                        @else
                                            <span>Juntar com a despesa de {{ $row['joins']['account'] }}{{ $row['joins']['category'] ? ' ('.$row['joins']['category'].')' : '' }}</span>
                                        @endif
                                    </label>
                                @elseif ($row['card'])
                                    <span class="self-start rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-700 sm:max-w-48 sm:shrink-0 sm:self-auto sm:truncate" data-card-payment>Fatura de {{ $row['card'] }}<span class="sr-only">: entra como transferência para o cartão, não como despesa</span></span>
                                @elseif ($row['category'])
                                    <span class="hidden shrink-0 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-700 sm:inline" title="Categoria definida por uma regra">{{ $row['category'] }}</span>
                                @endif
                            </span>
                            <span @class(['shrink-0 whitespace-nowrap text-right font-semibold tabular-nums sm:w-28', 'text-ink-500' => $row['duplicate'], 'text-expense-600' => ! $row['duplicate'] && $row['amount'] < 0, 'text-income-600' => ! $row['duplicate'] && $row['amount'] >= 0])>
                                {{ \App\Support\Money::fromCents($row['amount'])->format() }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <aside class="card h-fit p-5">
            <h2 class="text-sm font-semibold text-ink-900">Últimas importações</h2>
            @forelse ($batches as $batch)
                <div wire:key="batch-{{ $batch->id }}" class="mt-3 rounded-2xl bg-ink-50 px-3 py-2.5 text-sm">
                    <p class="truncate font-medium text-ink-800" title="{{ $batch->filename }}">{{ $batch->filename }}</p>
                    <p class="text-xs text-ink-500">
                        {{ $batch->account->name }} · {{ $batch->created_at->format('d/m/Y H:i') }}<br>
                        {{ $batch->imported_count }} {{ $batch->imported_count === 1 ? 'importado' : 'importados' }}{{ $batch->payments_count > 0 ? ' ('.$batch->payments_count.' de fatura)' : '' }}, {{ $batch->skipped_count }} {{ $batch->skipped_count === 1 ? 'ignorado' : 'ignorados' }}
                    </p>
                </div>
            @empty
                <p class="mt-2 text-sm text-ink-500">Nenhuma importação ainda.</p>
            @endforelse
        </aside>
    </div>
</div>
