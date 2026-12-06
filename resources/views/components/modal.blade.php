@props(['title', 'close' => 'closeModal'])

{{-- Rendered only while open (the parent decides with @if), so the form state lives in Livewire. --}}
<div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center"
     role="dialog" aria-modal="true" aria-labelledby="modal-title"
     x-data="{ opener: document.activeElement, destroy() { if (this.opener?.isConnected) this.opener.focus() } }"
     x-trap.noscroll="true"
     x-on:keydown.escape.window="$wire.{{ $close }}()" x-init="$nextTick(() => $el.querySelector('[autofocus]')?.focus())">
    <div class="absolute inset-0 bg-ink-900/40 backdrop-blur-sm" wire:click="{{ $close }}"></div>

    <div class="card relative max-h-[calc(100dvh-2rem)] w-full max-w-lg overflow-y-auto p-6 sm:p-7">
        <div class="flex items-start justify-between gap-4">
            <h2 id="modal-title" class="text-lg font-semibold text-ink-900">{{ $title }}</h2>
            <button type="button" wire:click="{{ $close }}" class="-m-2 rounded-xl p-2 text-ink-500 transition hover:bg-ink-100 hover:text-ink-700" aria-label="Fechar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" /></svg>
            </button>
        </div>

        <div class="mt-5">{{ $slot }}</div>
    </div>
</div>
