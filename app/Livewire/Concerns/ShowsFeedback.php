<?php

namespace App\Livewire\Concerns;

/**
 * Feedback for the last action, shown above the list until the next one. Kept on the
 * component instead of the session so it never leaks into the next page load.
 */
trait ShowsFeedback
{
    public ?string $notice = null;

    public ?string $problem = null;

    protected function say(string $message): void
    {
        [$this->notice, $this->problem] = [$message, null];
    }

    protected function complain(string $message): void
    {
        [$this->notice, $this->problem] = [null, $message];
    }
}
