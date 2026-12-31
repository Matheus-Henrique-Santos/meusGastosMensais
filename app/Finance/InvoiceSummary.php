<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\CreditCardInvoice;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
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
 *
 * A payment a sync brought to the card that still waits for the person to join it with the
 * expense of the bank account (PendingCardJoin) is, until then, a credit like a refund. The
 * ledger keeps counting it so (it points payments at invoices), but the screen of the
 * invoice asks for it apart: out of the total and out of what was paid, as "awaiting".
 */
final readonly class InvoiceSummary
{
    public function __construct(
        public CreditCardInvoice $invoice,
        public Money $total,
        public Money $paid,
        public Money $carried,
        public Money $pending,
        public Money $awaiting,
        public Money $awaitingCarried,
    ) {}

    /**
     * Every invoice of the card, oldest first, in one aggregate query.
     *
     * @param  bool  $awaitingApart  payments waiting to be joined left out of the total and kept in
     *                               $awaiting, for the person to see; the ledger leaves it false
     * @return list<self>
     */
    public static function forCard(Account $card, bool $awaitingApart = false): array
    {
        $credit = Money::zero();
        $awaitingCredit = Money::zero();
        $summaries = [];

        $invoices = CreditCardInvoice::query()
            ->where('credit_card_invoices.account_id', $card->id)
            ->leftJoin('transactions', 'transactions.invoice_id', '=', 'credit_card_invoices.id')
            ->groupBy('credit_card_invoices.id')
            ->select('credit_card_invoices.*')
            ->when(
                $awaitingApart,
                fn ($query) => $query
                    // The payments of this card that some pair still waits with.
                    ->leftJoinSub(
                        PendingCardJoin::query()
                            ->open()
                            ->whereIn('credit_id', Transaction::query()->select('id')->where('account_id', $card->id))
                            ->select('credit_id')
                            ->distinct(),
                        'waiting_joins',
                        'waiting_joins.credit_id',
                        '=',
                        'transactions.id',
                    )
                    ->selectRaw('coalesce(sum(case when transactions.paid and transactions.transfer_id is null and waiting_joins.credit_id is null then transactions.amount end), 0) as charges')
                    ->selectRaw('coalesce(sum(case when transactions.paid and transactions.transfer_id is null and waiting_joins.credit_id is not null then transactions.amount end), 0) as awaiting'),
                fn ($query) => $query
                    ->selectRaw('coalesce(sum(case when transactions.paid and transactions.transfer_id is null then transactions.amount end), 0) as charges'),
            )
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
                $awaitingApart ? Money::fromCents((int) $invoice->getAttribute('awaiting')) : Money::zero(),
                $awaitingCredit,
            );
            $summaries[] = $summary;
            $credit = $summary->creditLeft();
            $awaitingCredit = $summary->awaitingLeft();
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
     * What is still owed once the payments awaiting confirmation are joined, theirs and what
     * they leave over from earlier invoices: what paying now should suggest, or the same money
     * goes to the card twice. It is what the ledger, which counts them already, sees as owed.
     */
    public function remainingAfterAwaiting(): Money
    {
        $left = $this->remaining()->subtract($this->awaiting)->subtract($this->awaitingCarried);

        return $left->isNegative() ? Money::zero() : $left;
    }

    /**
     * What the payments awaiting confirmation leave over for the next invoice, as the card
     * issuer does with a payment bigger than the invoice.
     */
    public function awaitingLeft(): Money
    {
        $left = $this->awaiting->add($this->awaitingCarried)->subtract($this->remaining());

        return $left->isNegative() ? Money::zero() : $left;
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
            // Paid by what came to the card, as far as it is known: not overdue, not paid yet either.
            $this->remainingAfterAwaiting()->isZero() => InvoiceStatus::AwaitingConfirmation,
            $today->gt($this->invoice->due_on) => InvoiceStatus::Overdue,
            default => InvoiceStatus::Closed,
        };
    }
}
