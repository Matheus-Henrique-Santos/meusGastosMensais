<?php

namespace App\Finance;

enum InvoiceStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Paid = 'paid';
    case Overdue = 'overdue';
    /** Closed, and what it owes is covered by a payment that still waits to be confirmed. */
    case AwaitingConfirmation = 'awaiting_confirmation';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Aberta',
            self::Closed => 'Fechada',
            self::Paid => 'Paga',
            self::Overdue => 'Vencida',
            self::AwaitingConfirmation => 'A confirmar',
        };
    }
}
