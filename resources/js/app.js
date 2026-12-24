// Livewire injects its own runtime (and Alpine) on pages that use components.
// Application-wide scripts go here.
import { clearCorrectedErrors } from './form-errors';
import { manageFormFocus } from './form-focus';
import { handleExpiredPages } from './session-expired';

manageFormFocus();
handleExpiredPages();
clearCorrectedErrors();

// A Livewire action that removes the button the person pressed says where the focus goes:
// otherwise the browser drops it to <body> and the keyboard has to start over.
window.addEventListener('focus-item', ({ detail }) => {
    requestAnimationFrame(() => document.getElementById(detail?.id)?.focus());
});
