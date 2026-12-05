<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\CreditCardInvoice;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * What an invoice adds up to, derived from its transactions: purchases minus refunds
 * is the total, transfers into the card pointing at it are payments.
 */
final readonly class InvoiceSummary
{
    public function __construct(
        public CreditCardInvoice $invoice,
        public Money $total,
        public Money $paid,
    ) {}

    /**
     * Every invoice of the card, oldest first, in one aggregate query.
     *
     * @return list<self>
     */
    public static function forCard(Account $card): array
    {
        return CreditCardInvoice::query()
            ->where('credit_card_invoices.account_id', $card->id)
            ->leftJoin('transactions', 'transactions.invoice_id', '=', 'credit_card_invoices.id')
            ->groupBy('credit_card_invoices.id')
            ->select('credit_card_invoices.*')
            ->selectRaw('coalesce(sum(case when transactions.transfer_id is null then transactions.amount end), 0) as charges')
            ->selectRaw('coalesce(sum(case when transactions.transfer_id is not null then transactions.amount end), 0) as payments')
            ->orderBy('reference_month')
            ->get()
            ->map(fn (CreditCardInvoice $invoice) => new self(
                $invoice,
                Money::fromCents(-(int) $invoice->getAttribute('charges')),
                Money::fromCents((int) $invoice->getAttribute('payments')),
            ))
            ->values()
            ->all();
    }

    public function remaining(): Money
    {
        $remaining = $this->total->subtract($this->paid);

        return $remaining->isNegative() ? Money::zero() : $remaining;
    }

    public function status(?CarbonImmutable $today = null): InvoiceStatus
    {
        $today ??= CarbonImmutable::today();

        return match (true) {
            $today->lt($this->invoice->closing_on) => InvoiceStatus::Open,
            $this->remaining()->isZero() => InvoiceStatus::Paid,
            $today->gt($this->invoice->due_on) => InvoiceStatus::Overdue,
            default => InvoiceStatus::Closed,
        };
    }
}
