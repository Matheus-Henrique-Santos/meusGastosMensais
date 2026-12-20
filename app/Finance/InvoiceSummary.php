<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\CreditCardInvoice;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * What an invoice adds up to, derived from its transactions: purchases minus refunds
 * is the total, transfers into the card pointing at it are payments. Whatever an
 * invoice ends up in credit (paid more than it owed, or a refund bigger than its
 * purchases) is carried into the next one, as the card issuer does, so the money
 * is never lost between invoices.
 *
 * Only confirmed entries add up, the same ones that use the card's limit and count as
 * spending. Purchases still pending (a subscription not charged yet) are told apart.
 */
final readonly class InvoiceSummary
{
    public function __construct(
        public CreditCardInvoice $invoice,
        public Money $total,
        public Money $paid,
        public Money $carried,
        public Money $pending,
    ) {}

    /**
     * Every invoice of the card, oldest first, in one aggregate query.
     *
     * @return list<self>
     */
    public static function forCard(Account $card): array
    {
        $credit = Money::zero();
        $summaries = [];

        $invoices = CreditCardInvoice::query()
            ->where('credit_card_invoices.account_id', $card->id)
            ->leftJoin('transactions', 'transactions.invoice_id', '=', 'credit_card_invoices.id')
            ->groupBy('credit_card_invoices.id')
            ->select('credit_card_invoices.*')
            ->selectRaw('coalesce(sum(case when transactions.paid and transactions.transfer_id is null then transactions.amount end), 0) as charges')
            ->selectRaw('coalesce(sum(case when transactions.paid and transactions.transfer_id is not null then transactions.amount end), 0) as payments')
            ->selectRaw('coalesce(sum(case when not transactions.paid and transactions.transfer_id is null then transactions.amount end), 0) as pending')
            ->orderBy('reference_month')
            ->get();

        foreach ($invoices as $invoice) {
            $summary = new self(
                $invoice,
                Money::fromCents(-(int) $invoice->getAttribute('charges')),
                Money::fromCents((int) $invoice->getAttribute('payments')),
                $credit,
                Money::fromCents(-(int) $invoice->getAttribute('pending')),
            );
            $summaries[] = $summary;
            $credit = $summary->creditLeft();
        }

        return $summaries;
    }

    /**
     * What is still owed after payments and the credit brought from earlier invoices.
     */
    public function remaining(): Money
    {
        $balance = $this->balance();

        return $balance->isNegative() ? Money::zero() : $balance;
    }

    /**
     * The credit this invoice passes on to the next one.
     */
    public function creditLeft(): Money
    {
        $balance = $this->balance();

        return $balance->isNegative() ? $balance->negate() : Money::zero();
    }

    private function balance(): Money
    {
        return $this->total->subtract($this->paid)->subtract($this->carried);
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
