<?php

namespace App\Enums;

/** How a member prefers to receive alerts. WhatsApp needs the notifica-api driver. */
enum AlertChannel: string
{
    case Email = 'email';
    case WhatsApp = 'whatsapp';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'E-mail',
            self::WhatsApp => 'WhatsApp',
        };
    }
}
