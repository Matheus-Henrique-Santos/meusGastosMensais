/**
 * A Livewire action answered with 419 (the session is gone, or the page is older than a deploy of
 * the app) makes Livewire ask, in English, "This page has expired. Would you like to refresh the
 * page?". The notice in the layout says it in Portuguese instead, with a button to reload.
 *
 * Livewire 4 has `interceptRequest`; Livewire 3 only the `request` hook, which 4 still runs. Both
 * are tried, and either one showing the notice keeps Livewire's dialog away.
 */
function show() {
    const notice = document.getElementById('session-expired');
    if (!notice) return false;

    notice.hidden = false;
    notice.querySelector('button')?.focus();

    return true;
}

function register() {
    const livewire = window.Livewire;
    if (!livewire) return;

    if (typeof livewire.interceptRequest === 'function') {
        livewire.interceptRequest(({ onError }) => {
            onError?.(({ response, preventDefault }) => {
                if (response?.status === 419 && show()) preventDefault();
            });
        });
    }

    livewire.hook?.('request', ({ fail }) => {
        fail?.(({ status, preventDefault }) => {
            if (status === 419 && show()) preventDefault();
        });
    });
}

export function handleExpiredPages() {
    document.getElementById('session-expired')?.querySelector('button')?.addEventListener('click', () => window.location.reload());

    if (window.Livewire) register();
    else document.addEventListener('livewire:init', register, { once: true });
}
