/**
 * Livewire disables the form controls while a wire:submit request runs, and the browser
 * drops the focus of a disabled control to <body>: whoever uses the keyboard (or a screen
 * reader) would start again from the top of the page after every submit.
 *
 * Remembers the control that had the focus and gives it back once it is enabled again,
 * unless the focus already went somewhere else (a result, a dialog, another field).
 */
export function keepFocusOnSubmit(root = document) {
    root.addEventListener(
        'submit',
        ({ target: form }) => {
            const control = root.activeElement;

            if (!control || !form.contains(control)) return;

            const observer = new MutationObserver(() => {
                if (control.disabled) return;

                observer.disconnect();

                if (control.isConnected && root.activeElement === root.body) {
                    control.focus({ preventScroll: true });
                }
            });

            observer.observe(control, { attributeFilter: ['disabled'] });
        },
        { capture: true },
    );
}
