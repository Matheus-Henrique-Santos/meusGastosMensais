<?php

namespace App\Livewire\Concerns;

/**
 * Livewire keeps the validation errors between requests. The browser already hides the message
 * of a field once it is corrected (resources/js/form-errors.js); without this, any other action
 * of the page would bring it back for a value that was already changed. The action that sends
 * the form validates again, so a value that is still wrong gets its message back.
 *
 * Trait hook (updated + trait name), so it runs next to the component's own updated().
 */
trait ForgetsErrorsOfEditedFields
{
    public function updatedForgetsErrorsOfEditedFields(string $property): void
    {
        $this->resetErrorBag([$property, "{$property}.*"]);
    }
}
