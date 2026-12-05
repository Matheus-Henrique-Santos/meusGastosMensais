<?php

namespace App\Finance;

enum InvoiceStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Paid = 'paid';
    case Overdue = 'overdue';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Aberta',
            self::Closed => 'Fechada',
            self::Paid => 'Paga',
            self::Overdue => 'Vencida',
        };
    }
}
