<?php

namespace App\Import;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\InvoiceSummary;
use App\Models\Account;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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
 * @phpstan-type Card array{id: int, words: list<string>, owed: array<int, array{0: string, 1: int, 2: int}>, credits: array<int, array{0: string, 1: int}>}
 */
final class CardPayments
{
    /** How far apart the bank, the card and the person may have dated the same payment. */
    public const DAYS = 5;

    /** The rank claimOrder gives a line that cannot be paying a card. */
    public const NOT_A_PAYMENT = 3;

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

        $leg = self::near(Transaction::query(), $line->date)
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
     * as much when the description gives the whole name of the card (a partial payment).
     */
    public function cardPaid(StatementLine $line): ?CardPayment
    {
        if ($this->account->isCreditCard() || ! $line->amount->isNegative() || ! Text::mentionsCardPayment($line->description)) {
            return null;
        }

        $cards = $this->cards();
        $words = Text::words($line->description);
        $named = array_filter($cards, fn (array $card): bool => array_intersect($card['words'], $words) !== []);
        $paid = [];

        foreach ($named !== [] ? $named : $cards as $index => $card) {
            $match = $this->match($card, -$line->amount->cents, $line, Text::mentionsCard($line->description) && $card['words'] !== [] && array_diff($card['words'], $words) === []);

            if ($match !== null) {
                $paid[$index] = $match;
            }
        }

        if (count($paid) !== 1) {
            return null;
        }

        $index = (int) array_key_first($paid);
        [$this->cards[$index], $invoice] = $paid[$index];

        return new CardPayment($this->cards[$index]['id'], $invoice);
    }

    /**
     * In which order the lines of a statement get to claim a card payment, smallest first: when
     * two of the same amount could pay the same invoice ("FATURA LUZ" and "PAG FATURA NUBANK"),
     * the one that names a card (by its name, or the last digits in it) goes before the one that
     * only says "cartão", and that one before a "fatura" any company may send. Between equals,
     * the one dated closest to a payment the card's statement already has.
     *
     * @return array{0: int, 1: int}
     */
    public function claimOrder(StatementLine $line): array
    {
        if ($this->account->isCreditCard() || ! $line->amount->isNegative() || ! Text::mentionsCardPayment($line->description)) {
            return [self::NOT_A_PAYMENT, PHP_INT_MAX];
        }

        $words = Text::words($line->description);
        $rank = Text::mentionsCard($line->description) ? 1 : 2;
        $days = PHP_INT_MAX;

        foreach ($this->cards() as $card) {
            if ($card['words'] !== [] && array_intersect($card['words'], $words) !== []) {
                $rank = 0;
            }

            foreach ($card['credits'] as [$on, $credit]) {
                if ($credit === -$line->amount->cents) {
                    $days = min($days, (int) abs(CarbonImmutable::parse($on)->diffInDays($line->date)));
                }
            }
        }

        return [$rank, $days];
    }

    /**
     * The expense, among some of this very amount in the bank accounts, that paid this card.
     * One that names another card is out, one that names this card comes first. Without a
     * name, and with more than one card, two candidates are one too many.
     *
     * @param  Collection<int, Transaction>  $expenses
     */
    public static function expenseOf(Account $card, StatementLine $line, Collection $expenses): ?Transaction
    {
        $own = Text::words($card->name);
        $others = Account::query()
            ->where('user_id', $card->user_id)
            ->where('type', AccountType::CreditCard)
            ->whereKeyNot($card->id)
            ->pluck('name')
            ->map(fn (mixed $name): array => array_diff(Text::words((string) $name), $own));

        $expenses = $expenses->filter(fn (Transaction $expense): bool => Text::mentionsCardPayment($expense->description));
        $names = fn (Transaction $expense, array $words): bool => array_intersect($words, Text::words($expense->description)) !== [];

        $candidates = $expenses->filter(fn (Transaction $expense): bool => $names($expense, $own));

        if ($candidates->isEmpty()) {
            $candidates = $expenses->reject(fn (Transaction $expense): bool => $others->contains(fn (array $words): bool => $names($expense, $words)));

            if ($others->isNotEmpty() && $candidates->count() > 1) {
                return null;
            }
        }

        // Speaking of a card weighs more than the date: the power bill may be a direct debit too.
        return $candidates->sortBy([
            fn (Transaction $a, Transaction $b): int => Text::mentionsCard($b->description) <=> Text::mentionsCard($a->description),
            fn (Transaction $a, Transaction $b): int => abs($line->date->diffInDays($a->occurred_on)) <=> abs($line->date->diffInDays($b->occurred_on)),
        ])->first();
    }

    /**
     * Entries dated close enough to be the same payment.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public static function near(Builder $query, CarbonImmutable $date): Builder
    {
        return $query->whereBetween('occurred_on', [
            $date->subDays(self::DAYS)->toDateString(),
            $date->addDays(self::DAYS)->toDateString(),
        ]);
    }

    /**
     * The card with this payment taken off what it can still match, and the invoice it paid
     * when there is no doubt; null when the payment does not fit the card.
     *
     * @param  Card  $card
     * @return array{0: Card, 1: int|null}|null
     */
    private function match(array $card, int $cents, StatementLine $line, bool $partial): ?array
    {
        $from = $line->date->subDays(self::DAYS)->toDateString();
        $until = $line->date->addDays(self::DAYS)->toDateString();

        foreach ($card['credits'] as $i => [$date, $credit]) {
            if ($credit === $cents && $date >= $from && $date <= $until) {
                unset($card['credits'][$i]);

                return [$card, null];
            }
        }

        $closed = array_filter($card['owed'], fn (array $owed): bool => $owed[1] > 0 && $owed[0] <= $line->date->toDateString());

        // Newest first: a subscription makes invoices of the same amount, each paid when it closed.
        foreach (array_reverse($closed, true) as $i => [, $owed, $invoice]) {
            if ($owed === $cents) {
                $card['owed'][$i][1] = 0;

                return [$card, $invoice];
            }
        }

        $total = array_sum(array_column($closed, 1));

        if ($total === 0 || ! ($cents === $total || ($partial && $cents <= $total))) {
            return null;
        }

        // The ledger pays the oldest invoice first; whatever is left can match the next line.
        foreach (array_keys($closed) as $i) {
            $used = min($cents, $card['owed'][$i][1]);
            $card['owed'][$i][1] -= $used;
            $cents -= $used;
        }

        return [$card, null];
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
                    $owed[] = [$summary->invoice->closing_on->toDateString(), $summary->remaining()->cents, $summary->invoice->id];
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
