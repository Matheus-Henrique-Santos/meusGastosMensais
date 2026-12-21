// Livewire injects its own runtime (and Alpine) on pages that use components.
// Application-wide scripts go here.
import { clearCorrectedErrors } from './form-errors';
import { manageFormFocus } from './form-focus';

manageFormFocus();
clearCorrectedErrors();
