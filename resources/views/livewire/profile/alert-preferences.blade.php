<div>
    <x-page-header title="Avisos" description="Como você quer saber quando um orçamento chega a 80% ou passa de 100%." />

    <x-flash :status="$notice" :error="$problem" />

    <section class="card max-w-xl p-6" aria-labelledby="alerts-title">
        <h2 id="alerts-title" class="font-semibold text-ink-900">Receber avisos por</h2>
        <form wire:submit="save" class="mt-4 space-y-5" novalidate>
            <fieldset>
                <legend class="sr-only">Canal dos avisos</legend>
                <div role="radiogroup" aria-label="Canal dos avisos" class="grid grid-cols-2 gap-2" @invalid('channel')>
                    @foreach ($options as $option)
                        <label @class([
                            'flex cursor-pointer items-center justify-center gap-2 rounded-xl border px-3 py-2.5 text-sm font-medium focus-within:ring-2 focus-within:ring-brand-500',
                            'border-brand-500 bg-brand-50 text-brand-800' => $channel === $option->value,
                            'border-ink-200 text-ink-700 hover:bg-ink-50' => $channel !== $option->value,
                        ])>
                            <input type="radio" wire:model.live="channel" name="channel" value="{{ $option->value }}" class="sr-only">
                            {{ $option->label() }}
                        </label>
                    @endforeach
                </div>
                @error('channel') <p id="{{ \App\Support\FieldError::id('channel') }}" class="field-error">{{ $message }}</p> @enderror
                <p class="mt-2 text-xs text-ink-500">
                    @if ($channel === 'email')
                        Os avisos vão para {{ $email }}.
                    @elseif ($whatsAppAvailable)
                        Os avisos vão pelo WhatsApp para o celular abaixo.
                    @else
                        O WhatsApp ainda não está ligado neste ambiente; até lá os avisos vão para {{ $email }}.
                    @endif
                </p>
            </fieldset>

            <div>
                <label for="alert-phone" class="field-label">Celular com DDD @if ($channel !== 'whatsapp')<span class="font-normal text-ink-500">(opcional)</span>@endif</label>
                <input id="alert-phone" type="tel" inputmode="numeric" autocomplete="tel-national" wire:model="phone" maxlength="16" class="field-input" placeholder="(11) 98765-4321"
                       @invalid('phone')>
                @error('phone') <p id="{{ \App\Support\FieldError::id('phone') }}" class="field-error">{{ $message }}</p> @enderror
            </div>

            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">Salvar preferência</x-button>
        </form>
    </section>
</div>
