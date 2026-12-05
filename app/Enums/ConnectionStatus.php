<?php

namespace App\Enums;

enum ConnectionStatus: string
{
    case Active = 'active';
    case Failing = 'failing';
    case Disconnected = 'disconnected';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Conectado',
            self::Failing => 'Com erro',
            self::Disconnected => 'Desconectado',
        };
    }

    /**
     * Failing connections still sync: the next run may well succeed.
     */
    public function syncs(): bool
    {
        return $this !== self::Disconnected;
    }
}
