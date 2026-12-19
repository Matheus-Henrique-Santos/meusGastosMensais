const INVALID = '[aria-invalid="true"]';

/**
 * Where the keyboard focus goes after a form is submitted: to the first field with an
 * error or, with nothing to fix, back to where it was.
 *
 * Plain forms come back as a new page, so the field is focused on load. Livewire forms stay
 * on the page: Livewire disables the button while the request runs and the browser drops the
 * focus of a disabled control to <body>, so the button being enabled again marks the end of
 * the request. A focus that already went somewhere else (a result, a dialog) is kept.
 */
export function manageFormFocus(root = document) {
    root.querySelector(`form[method="POST"] ${INVALID}`)?.focus();

    root.addEventListener(
        'submit',
        ({ target: form, submitter }) => {
            const control = root.activeElement;
            const button = submitter ?? control;

            if (!button || !form.contains(control) || !form.hasAttribute('wire:submit')) return;

            const observer = new MutationObserver(() => {
                if (button.disabled) return;

                observer.disconnect();

                // Next frame: the new HTML, with or without errors, is already in place.
                requestAnimationFrame(() => {
                    const field = form.querySelector(INVALID);

                    if (field) {
                        field.focus();
                    } else if (control.isConnected && root.activeElement === root.body) {
                        control.focus({ preventScroll: true });
                    }
                });
            });

            observer.observe(button, { attributeFilter: ['disabled'] });
        },
        { capture: true },
    );
}
