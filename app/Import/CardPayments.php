<?php

namespace App\Import;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\InvoiceSummary;
use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tells which lines of a statement are a credit card invoice being paid, so that the money
 * is not counted twice: as the purchases on the card and as an expense of the bank account.
 *
 * "Fatura" is also what phone and power companies send, so the description alone is never
 * enough. A card is only picked when the numbers agree, and for a single card; anything
 * else stays the plain expense the statement says it is.
 *
 * Holds what was already matched: one instance reads one statement.
 *
 * @phpstan-type Card array{id: int, words: list<string>, owed: array<int, array{0: string, 1: int}>, credits: array<int, array{0: string, 1: int}>}
 */
final class CardPayments
{
    /** How far apart the bank, the card and the person may have dated the same payment. */
    public const DAYS = 5;

    /** @var array<int, Card>|null */
    private ?array $cards = null;

    /** @var list<int> */
    private array $taken = [];

    public function __construct(private readonly Account $account) {}

    /**
     * The leg, in this account, of a payment the person already recorded ("Pagar fatura" or
     * a transfer) and that this line only confirms.
     */
    public function recorded(StatementLine $line): ?int
    {
        $fromBank = ! $this->account->isCreditCard();

        $isPayment = $fromBank
            ? $line->amount->isNegative() && Text::mentionsCardPayment($line->description)
            : ! $line->amount->isNegative() && Text::isInvoicePayment($line->description);

        if (! $isPayment) {
            return null;
        }

        $leg = self::near(Transaction::query(), $line)
            ->where('account_id', $this->account->id)
            ->where('type', TransactionType::Transfer)
            ->where('amount', $line->amount->cents)
            ->whereNull('import_key')
            ->whereKeyNot($this->taken)
            ->when($fromBank, fn (Builder $query) => $query->whereIn('transfer_id', Transaction::query()
                ->select('transfer_id')
                ->where('user_id', $this->account->user_id)
                ->whereNotNull('transfer_id')
                ->whereHas('account', fn (Builder $account) => $account->where('type', AccountType::CreditCard))))
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->first(['id']);

        if ($leg !== null) {
            $this->taken[] = $leg->id;
        }

        return $leg?->id;
    }

    /**
     * The card whose invoice this line paid, when it is clear which one. It must be a card
     * that received this very amount around the date, or that owed it: exactly, or at least
     * as much when the description names the card (a partial payment).
     */
    public function cardPaid(StatementLine $line): ?int
    {
        if ($this->account->isCreditCard() || ! $line->amount->isNegative() || ! Text::mentionsCardPayment($line->description)) {
            return null;
        }

        $cards = $this->cards();
        $words = Text::words($line->description);
        $named = array_filter($cards, fn (array $card): bool => array_intersect($card['words'], $words) !== []);
        $paid = [];

        foreach ($named !== [] ? $named : $cards as $index => $card) {
            $match = $this->match($card, -$line->amount->cents, $line, $named !== []);

            if ($match !== null) {
                $paid[$index] = $match;
            }
        }

        if (count($paid) !== 1) {
            return null;
        }

        $index = (int) array_key_first($paid);
        $this->cards[$index] = $paid[$index];

        return $paid[$index]['id'];
    }

    /**
     * Entries dated close enough to the line to be the same payment.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public static function near(Builder $query, StatementLine $line): Builder
    {
        return $query->whereBetween('occurred_on', [
            $line->date->subDays(self::DAYS)->toDateString(),
            $line->date->addDays(self::DAYS)->toDateString(),
        ]);
    }

    /**
     * The card with this payment taken off what it can still match, or null when the
     * payment does not fit it.
     *
     * @param  Card  $card
     * @return Card|null
     */
    private function match(array $card, int $cents, StatementLine $line, bool $named): ?array
    {
        $from = $line->date->subDays(self::DAYS)->toDateString();
        $until = $line->date->addDays(self::DAYS)->toDateString();

        foreach ($card['credits'] as $i => [$date, $credit]) {
            if ($credit === $cents && $date >= $from && $date <= $until) {
                unset($card['credits'][$i]);

                return $card;
            }
        }

        $closed = array_filter($card['owed'], fn (array $owed): bool => $owed[1] > 0 && $owed[0] <= $line->date->toDateString());

        foreach ($closed as $i => [, $owed]) {
            if ($owed === $cents) {
                $card['owed'][$i][1] = 0;

                return $card;
            }
        }

        $total = array_sum(array_column($closed, 1));

        if ($total === 0 || ! ($cents === $total || ($named && $cents <= $total))) {
            return null;
        }

        // The ledger pays the oldest invoice first; whatever is left can match the next line.
        foreach (array_keys($closed) as $i) {
            $used = min($cents, $card['owed'][$i][1]);
            $card['owed'][$i][1] -= $used;
            $cents -= $used;
        }

        return $card;
    }

    /**
     * The person's cards, with what each invoice still owes and the payments that came in
     * the card's own statement. Read once, and only if some line looks like a payment.
     *
     * @return array<int, Card>
     */
    private function cards(): array
    {
        if ($this->cards !== null) {
            return $this->cards;
        }

        $this->cards = [];

        $accounts = Account::query()
            ->where('user_id', $this->account->user_id)
            ->where('type', AccountType::CreditCard)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get();

        foreach ($accounts as $account) {
            if ($account->billingCycle() === null) {
                continue;
            }

            $owed = [];

            foreach (InvoiceSummary::forCard($account) as $summary) {
                if (! $summary->remaining()->isZero()) {
                    $owed[] = [$summary->invoice->closing_on->toDateString(), $summary->remaining()->cents];
                }
            }

            $this->cards[] = [
                'id' => $account->id,
                'words' => Text::words($account->name),
                'owed' => $owed,
                'credits' => Transaction::query()
                    ->where('account_id', $account->id)
                    ->where('type', TransactionType::Income)
                    ->where('invoice_payment', true)
                    ->where('paid', true)
                    ->orderBy('occurred_on')
                    ->get(['id', 'occurred_on', 'amount'])
                    ->map(fn (Transaction $credit): array => [$credit->occurred_on->toDateString(), $credit->amount->cents])
                    ->all(),
            ];
        }

        return $this->cards;
    }
}
