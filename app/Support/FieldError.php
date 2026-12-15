<?php

namespace App\Support;

use Illuminate\Support\ViewErrorBag;

/**
 * Ties a field's validation message to the field itself, so screen readers announce
 * the error when the field gets focus: the message gets a stable id and the field
 * points to it with aria-describedby (and aria-invalid) only while the error exists.
 */
final class FieldError
{
    /** "form.items.0.quantity" → "erro-form-items-0-quantity". */
    public static function id(string $key): string
    {
        return 'erro-'.trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($key)), '-');
    }

    /**
     * Attributes for the field: empty when valid, unless it has a hint (the id of the help
     * text under it), which is described always and read before the error.
     */
    public static function attributes(?ViewErrorBag $errors, string $key, ?string $hint = null): string
    {
        $invalid = $errors !== null && $errors->has($key);
        $described = array_filter([$hint, $invalid ? self::id($key) : null]);

        return trim(($invalid ? 'aria-invalid="true" ' : '').($described === [] ? '' : 'aria-describedby="'.e(implode(' ', $described)).'"'));
    }
}
