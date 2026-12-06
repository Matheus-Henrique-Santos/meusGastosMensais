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

    /** Attributes for the field: empty when valid. */
    public static function attributes(string $key, ?ViewErrorBag $errors): string
    {
        if ($errors === null || ! $errors->has($key)) {
            return '';
        }

        return 'aria-invalid="true" aria-describedby="'.e(self::id($key)).'"';
    }
}
