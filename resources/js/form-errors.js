/**
 * Takes a field's error message away as soon as the field is corrected, without waiting for
 * the form to be sent again.
 *
 * "Corrected" is decided when the field is left (change event), so the message can still be
 * read while typing, and only for a value the browser accepts (required, min, pattern…) that
 * is not empty: going back to "Escolha…" or erasing the value is not a correction. The server
 * has the last word when the form is sent. The message keeps its space on the page; collapsing
 * it would move the buttons away from a click that is already under way.
 *
 * Livewire forms: the component forgets the error of the edited field on its next request
 * (App\Livewire\Concerns\ForgetsErrorsOfEditedFields), so it does not come back with the HTML
 * of another action of the page.
 */
export function clearCorrectedErrors(root = document) {
    root.addEventListener('change', ({ target: field }) => {
        if (!(field instanceof HTMLElement) || field.getAttribute('aria-invalid') !== 'true') return;
        if (typeof field.checkValidity !== 'function' || !field.checkValidity()) return;
        if (typeof field.value === 'string' && field.value.trim() === '') return;

        field.removeAttribute('aria-invalid');

        const others = (field.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((id) => {
            if (id === '') return false;
            const message = root.getElementById(id);
            if (!message?.classList.contains('field-error')) return true;
            message.toggleAttribute('data-corrected', true);
            return false;
        });

        if (others.length > 0) field.setAttribute('aria-describedby', others.join(' '));
        else field.removeAttribute('aria-describedby');
    });
}
