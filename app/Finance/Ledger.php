<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Events\ExpensesRecorded;
use App\Import\CardPayment;
use App\Import\CardPayments;
use App\Import\StatementLine;
use App\Import\Text;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCardInvoice;
use App\Models\ImportBatch;
use App\Models\PendingCardJoin;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The only writer of transactions. It owns the rules that keep balances right:
 * signed amounts, categories of the matching kind, accounts of the same user, and
 * transfers written, changed and deleted as one pair inside a database transaction.
 */
class Ledger
{
    public const MAX_INSTALLMENTS = 48;

    /** R$ 999.999.999,99: the most one entry may move, same cap as the API. */
    public const MAX_ENTRY_CENTS = 99_999_999_999;

    /**
     * Records a new entry, or changes an existing one, and returns the transaction the
     * user sees (for a transfer: the leg leaving the origin account).
     *
     * $user owns the accounts and categories; $actor is who typed it in, when that is
     * someone of the owner's household writing in a shared account.
     */
    public function save(User $user, Entry $entry, ?Transaction $existing = null, ?User $actor = null): Transaction
    {
        if ($existing !== null && $existing->isTransfer() !== ($entry->type === TransactionType::Transfer)) {
            throw InvalidEntry::typeChange();
        }

        if ($entry->amount->isZero() || $entry->amount->isNegative()) {
            throw InvalidEntry::nonPositiveAmount();
        }

        self::guardMagnitude($entry->amount);

        if ($existing?->isInstallment()) {
            throw InvalidEntry::installmentLocked();
        }

        if ($existing?->isRefundCredit()) {
            throw InvalidEntry::refundLocked();
        }

        $key = $existing === null ? $entry->submissionKey : null;

        if ($key !== null && ($submitted = $this->submitted($user, $key)) !== null) {
            return $submitted;
        }

        try {
            $transaction = DB::transaction(function () use ($user, $entry, $existing, $actor, $key): Transaction {
                $transaction = $entry->type === TransactionType::Transfer
                    ? $this->writeTransfer($user, $entry, $existing, $actor ?? $user)
                    : $this->writeSingle($user, $entry, $existing, $actor ?? $user);

                if ($key !== null) {
                    $transaction->forceFill(['submission_key' => $key])->save();
                }

                return $transaction;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same form sent twice at once: the other request recorded it.
            return ($key !== null ? $this->submitted($user, $key) : null) ?? throw $e;
        }

        if ($entry->type === TransactionType::Expense && $entry->paid) {
            $this->expensesRecorded($user->id, [$entry->occurredOn]);
        }

        return $transaction;
    }

    /** The entry a form submission already recorded (for a transfer: the leg leaving). */
    private function submitted(User $user, string $key): ?Transaction
    {
        return Transaction::query()->where('user_id', $user->id)->where('submission_key', $key)->first();
    }

    /**
     * Writes imported statement lines as paid income/expense entries of one account,
     * skipping any whose import key the account already has. Returns how many were written.
     *
     * On a credit card, a payment read from the statement goes on the invoice it pays, not
     * on the one open on its date (see settlePayments).
     *
     * A line that paid a card invoice ($paid) is written as a transfer to that card, joined
     * with the payment the card's statement already brought when the person confirmed it. The
     * other way round, a payment in the card's statement takes along the expense that an
     * earlier import of the bank account left without a card.
     *
     * @param  array<string, StatementLine>  $lines  keyed by import key
     * @param  array<string, int>  $categories  category id by import key (from the person's rules)
     * @param  array<string, CardPayment>  $paid  what each line paid, by import key (see CardPayments)
     * @param  array<string, int>|null  $join  the other side each line takes along, as confirmed by the
     *                                         person: on a card, the expense of a bank account (see
     *                                         joinableExpense); on a bank account, the payment in the
     *                                         card (see joinableCredit). Null to look for it here
     */
    public function import(User $user, Account $account, ImportBatch $batch, array $lines, array $categories = [], array $paid = [], ?array $join = null): int
    {
        if ($account->user_id !== $user->id) {
            throw InvalidEntry::unknownAccount();
        }

        if ($account->isArchived()) {
            throw InvalidEntry::archivedAccount();
        }

        $now = now();
        $rows = [];
        $payments = [];
        $toCards = [];
        $owned = $user->categories()->whereKey(array_unique($categories))->get(['id', 'kind'])->keyBy('id');
        $cycle = $account->billingCycle();
        $invoices = [];

        foreach ($lines as $key => $line) {
            if ($line->amount->isZero()) {
                continue;
            }

            self::guardMagnitude($line->amount);

            $category = $categories[$key] ?? null;
            $kind = $line->amount->isNegative() ? CategoryKind::Expense : CategoryKind::Income;

            if ($category !== null && $owned->get($category)?->kind !== $kind) {
                throw InvalidEntry::unknownCategory();
            }

            $row = [
                'user_id' => $user->id,
                'account_id' => $account->id,
                'category_id' => $category,
                'type' => ($line->amount->isNegative() ? TransactionType::Expense : TransactionType::Income)->value,
                'amount' => $line->amount->cents,
                'occurred_on' => $line->date->toDateString(),
                'description' => mb_substr($line->description, 0, 140),
                'paid' => true,
                'import_batch_id' => $batch->id,
                'import_key' => (string) $key,
                'invoice_id' => $cycle === null ? null : ($invoices[$cycle->invoiceMonthFor($line->date)->toDateString()]
                    ??= $this->invoice($account, $cycle, $cycle->invoiceMonthFor($line->date))->id),
                'invoice_payment' => $this->paysInvoice($account, $line->amount->isNegative() ? TransactionType::Expense : TransactionType::Income, $line->description),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (isset($paid[$key])) {
                // The payment already in the card's statement it becomes one with: any, when
                // nobody was asked; else only the one the person confirmed (none if not asked).
                $credit = $join === null ? null : ($join[(string) $key] ?? false);
                $toCards[] = [$row, $line, $this->account($user, $paid[$key]->cardId, 'toAccountId', null), $paid[$key]->invoiceId, $credit];
            } else {
                $rows[] = $row;

                if ($cycle !== null && $row['invoice_payment']) {
                    $payments[$key] = $line;
                }
            }
        }

        $written = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $written += Transaction::query()->insertOrIgnore($chunk);
        }

        if ($cycle !== null && $written > 0) {
            $this->settlePayments($account, array_map(strval(...), array_keys($payments)));
        }

        foreach ($payments as $key => $line) {
            if ($join === null || isset($join[(string) $key])) {
                $this->joinExpense($account, $line, (string) $key, $join[(string) $key] ?? null);
            }
        }

        usort($toCards, fn (array $a, array $b): int => $a[0]['occurred_on'] <=> $b[0]['occurred_on']);

        foreach ($toCards as [$row, $line, $card, $invoiceId, $credit]) {
            $written += $this->importCardPayment($user, $row, $line, $card, $invoiceId, $credit);
        }

        if ($written > 0) {
            $this->expensesRecorded($user->id, array_map(
                fn (StatementLine $line): CarbonImmutable => $line->date,
                array_filter($lines, fn (StatementLine $line): bool => $line->amount->isNegative()),
            ));
        }

        return $written;
    }

    /**
     * Writes a statement line as the transfer that paid a card invoice. When the payment is
     * already on the card, read from its own statement, the two become one transfer.
     *
     * @param  array<string, mixed>  $row  the line, ready to insert as an expense; its category is
     *                                     kept aside, to come back if the person takes it back
     * @param  int|false|null  $creditId  the payment of the card to join: null for any that fits,
     *                                    false for none (a new side is written on the card)
     */
    private function importCardPayment(User $user, array $row, StatementLine $line, Account $card, ?int $invoiceId, int|false|null $creditId = null): int
    {
        $transferId = (string) Str::uuid();
        $out = ['type' => TransactionType::Transfer->value, 'category_id' => null, 'category_before_join_id' => $row['category_id'], 'transfer_id' => $transferId] + $row;

        // The unique index has the last word here too: imported meanwhile, nothing to pair.
        if (Transaction::query()->insertOrIgnore([$out]) === 0) {
            return 0;
        }

        $credit = $creditId === false ? null : $this->cardCredit($card, $line->date, -$line->amount->cents, only: $creditId);

        if ($credit !== null) {
            $this->becomeLeg($credit, $transferId);

            return 1;
        }

        $entry = new Entry(
            type: TransactionType::Transfer,
            amount: $line->amount->negate(),
            occurredOn: $line->date,
            description: (string) $row['description'],
            accountId: (int) $row['account_id'],
            toAccountId: $card->id,
        );
        $leg = new Transaction;
        // Statements may come newest first: what paid December must not go to an older invoice.
        $invoice = $invoiceId !== null ? CreditCardInvoice::query()->where('account_id', $card->id)->find($invoiceId) : null;
        $this->writeLeg($leg, $user, $card, $entry->amount, $entry, $transferId, $invoice ?? $this->paymentInvoice($card, $entry, $leg));

        return 1;
    }

    /**
     * The payment of this amount, around this date, that came in the card's own statement.
     *
     * @param  list<int>  $except  payments already taken by other lines of the same statement
     */
    private function cardCredit(Account $card, CarbonImmutable $date, int $cents, bool $lock = true, ?int $only = null, array $except = []): ?Transaction
    {
        return CardPayments::near(Transaction::query(), $date)
            ->where('account_id', $card->id)
            ->where('type', TransactionType::Income)
            ->where('invoice_payment', true)
            ->where('paid', true)
            ->where('amount', $cents)
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->whereKeyNot($except)
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * The payment, already in the statement of the card, that this line of a bank account would
     * take along when imported as the transfer that paid it (see importCardPayment): shown for
     * the person to confirm, as the other way round (see joinableExpense).
     *
     * @param  list<int>  $except  payments already taken by other lines of the same statement
     */
    public function joinableCredit(Account $bank, StatementLine $line, CardPayment $payment, array $except = []): ?Transaction
    {
        if ($bank->isCreditCard() || ! $line->amount->isNegative()) {
            return null;
        }

        $card = Account::query()->where('user_id', $bank->user_id)->find($payment->cardId);

        return $card === null ? null : $this->cardCredit($card, $line->date, -$line->amount->cents, lock: false, except: $except);
    }

    /**
     * The person says that an expense of a bank account was a card invoice being paid, which
     * the statement did not make clear: it becomes the transfer it would have been, joined
     * with the payment in the card's statement when that is already here.
     */
    public function markAsCardPayment(User $user, Transaction $expense, int $cardId): Transaction
    {
        return DB::transaction(function () use ($user, $expense, $cardId): Transaction {
            $this->lockImports($user->id);

            $expense = Transaction::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($expense->id);

            if (! self::canPayCard($expense)) {
                throw InvalidEntry::notACardPayment();
            }

            $card = $this->account($user, $cardId, 'cardId', null);

            if ($card->billingCycle() === null) {
                throw InvalidEntry::notACard();
            }

            $date = CarbonImmutable::parse($expense->occurred_on);
            $amount = $expense->amount->negate();
            $credit = $this->cardCredit($card, $date, $amount->cents);
            $transferId = (string) Str::uuid();
            // The card already got it: what was only scheduled has happened.
            $expense->paid = $expense->paid || $credit !== null;
            $this->becomeLeg($expense, $transferId);

            if ($credit !== null) {
                $this->becomeLeg($credit, $transferId);

                return $expense;
            }

            $entry = new Entry(
                type: TransactionType::Transfer,
                amount: $amount,
                occurredOn: $date,
                description: $expense->description,
                accountId: $expense->account_id,
                paid: $expense->paid,
                toAccountId: $card->id,
            );
            $leg = new Transaction;
            $leg->created_by = $expense->created_by;
            $this->writeLeg($leg, $user, $card, $amount, $entry, $transferId, $this->invoiceOwing($card, $amount, $date) ?? $this->paymentInvoice($card, $entry, $leg));

            return $expense;
        });
    }

    /**
     * Undoes it, also when the import was the one that decided: the money left the account as
     * an expense, and the card keeps only the payment it already had, if any.
     */
    public function unmarkCardPayment(Transaction $transfer): Transaction
    {
        return DB::transaction(function () use ($transfer): Transaction {
            $this->lockImports($transfer->user_id);

            if ($this->cardPaidBy($transfer) === null) {
                throw InvalidEntry::notACardPayment();
            }

            [$expense, $credit] = $this->legs($transfer);

            if ($credit->import_key !== null || $credit->invoice_payment) {
                $credit->forceFill(['type' => TransactionType::Income, 'transfer_id' => null, 'invoice_payment' => true, 'category_id' => $this->categoryBack($credit, CategoryKind::Income), 'category_before_join_id' => null])->save();
            } else {
                $credit->delete();
            }

            // With the category it had before the payment took it (gone, if deleted meanwhile).
            $expense->forceFill(['type' => TransactionType::Expense, 'transfer_id' => null, 'category_id' => $this->categoryBack($expense, CategoryKind::Expense), 'category_before_join_id' => null])->save();

            if ($expense->paid) {
                $this->expensesRecorded($expense->user_id, [CarbonImmutable::parse($expense->occurred_on)]);
            }

            return $expense;
        });
    }

    /** The category the entry had before it became a leg, if it is still of that person and kind. */
    private function categoryBack(Transaction $transaction, CategoryKind $kind): ?int
    {
        if ($transaction->category_before_join_id === null) {
            return null;
        }

        $id = Category::query()
            ->where('user_id', $transaction->user_id)
            ->where('kind', $kind)
            ->whereKey($transaction->category_before_join_id)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Whether an entry may turn out to be a card invoice being paid: a whole expense of a bank account. */
    public static function canPayCard(Transaction $expense): bool
    {
        return $expense->type === TransactionType::Expense
            && $expense->amount->isNegative()
            && ! $expense->isInstallment()
            && ! $expense->account->isCreditCard();
    }

    /** The card a transfer from a bank account pays; null for any other entry. */
    public function cardPaidBy(Transaction $transfer): ?Account
    {
        if (! $transfer->isTransfer()) {
            return null;
        }

        [$out, $in] = $this->legs($transfer);
        $out->loadMissing('account');
        $in->loadMissing('account');

        return $in->account->isCreditCard() && ! $out->account->isCreditCard() ? $in->account : null;
    }

    /** The latest invoice closed by that date that owes exactly this amount. */
    private function invoiceOwing(Account $card, Money $amount, CarbonImmutable $date): ?CreditCardInvoice
    {
        $found = null;

        foreach (InvoiceSummary::forCard($card) as $summary) {
            if ($summary->invoice->closing_on->lte($date) && $summary->remaining()->cents === $amount->cents) {
                $found = $summary->invoice;
            }
        }

        return $found;
    }

    /**
     * Takes what some imports brought from one bank account to another of the same person, with
     * what was deleted from them, so the next sync does not bring it back. Stays behind what
     * the other account already has and the transfers between the two. Returns how many moved.
     *
     * @param  list<int>  $batches
     */
    public function moveImported(Account $from, Account $to, array $batches): int
    {
        if ($from->user_id !== $to->user_id || $from->id === $to->id) {
            throw InvalidEntry::unknownAccount('toAccountId');
        }

        if ($to->isArchived()) {
            throw InvalidEntry::archivedAccount('toAccountId');
        }

        // On a card each entry belongs to an invoice, and a payment is not an income.
        if ($from->isCreditCard() || $to->isCreditCard()) {
            throw InvalidEntry::movesOnlyBankAccounts();
        }

        return DB::transaction(function () use ($from, $to, $batches): int {
            $this->lockImports($from->user_id);

            $ids = $this->movable($from, $to, $batches)->pluck('id');

            foreach ($ids->chunk(500) as $chunk) {
                Transaction::query()->whereKey($chunk->all())->update(['account_id' => $to->id]);
            }

            $dismissed = DB::table('dismissed_imports')->where('account_id', $from->id)->whereIn('import_batch_id', $batches)->get(['import_key', 'import_batch_id']);

            foreach ($dismissed->chunk(500) as $chunk) {
                DB::table('dismissed_imports')->insertOrIgnore($chunk->map(fn (object $row): array => ['account_id' => $to->id] + (array) $row)->values()->all());
            }

            // The history of imports follows, unless something of the batch stayed.
            ImportBatch::query()->whereKey($batches)->where('account_id', $from->id)
                ->whereDoesntHave('transactions', fn ($query) => $query->where('account_id', $from->id))
                ->update(['account_id' => $to->id]);

            return $ids->count();
        });
    }

    /**
     * How many entries moveImported() would move.
     *
     * @param  list<int>  $batches
     */
    public function countMovable(Account $from, Account $to, array $batches): int
    {
        return $this->movable($from, $to, $batches)->count();
    }

    /**
     * @param  list<int>  $batches
     * @return Builder<Transaction>
     */
    private function movable(Account $from, Account $to, array $batches): Builder
    {
        $there = fn (string $column): Builder => Transaction::query()->select($column)->where('account_id', $to->id)->whereNotNull($column);

        return Transaction::query()
            ->where('account_id', $from->id)
            ->whereIn('import_batch_id', $batches)
            ->whereNotIn('import_key', $there('import_key'))
            ->where(fn (Builder $query) => $query->whereNull('transfer_id')->orWhereNotIn('transfer_id', $there('transfer_id')));
    }

    /** One import at a time per person: the bank account and the card may come in at once. */
    public function lockImports(int $userId): void
    {
        User::query()->whereKey($userId)->lock('for no key update')->value('id');
    }

    /**
     * The bank account was imported before the card: the payment is there as an expense. Now
     * that the card confirms it, both become one transfer. Nothing happens when it is not
     * clear which expense it was (see CardPayments).
     */
    private function joinExpense(Account $card, StatementLine $line, string $key, ?int $expenseId = null): void
    {
        $credit = Transaction::query()->where('account_id', $card->id)->where('import_key', $key)->whereNull('transfer_id')->first();

        if ($credit === null) {
            return;
        }

        // The one the person saw and confirmed, and only while it still fits.
        $expense = $this->expenseToJoin($card, $line, lock: true, only: $expenseId);

        if ($expense === null) {
            return;
        }

        $transferId = (string) Str::uuid();
        $this->becomeLeg($expense, $transferId);
        $this->becomeLeg($credit, $transferId);
    }

    /**
     * The person confirms that a payment of the card is the expense of a bank account it was
     * shown with (see BankSync), whichever of the two a sync brought: both become one transfer,
     * the expense keeping its category aside for the undo. The payment may also have been typed
     * in on the card. False, with nothing changed, when either was joined, edited or deleted
     * meanwhile, or the expense no longer fits the payment.
     */
    public function joinCardPayment(Transaction $credit, int $expenseId): bool
    {
        return DB::transaction(function () use ($credit, $expenseId): bool {
            $this->lockImports($credit->user_id);

            $credit = Transaction::query()
                ->whereKey($credit->id)
                ->whereNull('transfer_id')
                ->where('type', TransactionType::Income)
                ->where('invoice_payment', true)
                ->with('account')
                ->lockForUpdate()
                ->first();

            if ($credit === null || ! $credit->account->isCreditCard()) {
                return false;
            }

            $line = new StatementLine(CarbonImmutable::parse($credit->occurred_on), $credit->amount, $credit->description);
            $expense = $this->expenseToJoin($credit->account, $line, lock: true, only: $expenseId);

            if ($expense === null) {
                return false;
            }

            $transferId = (string) Str::uuid();
            $this->becomeLeg($expense, $transferId);
            $this->becomeLeg($credit, $transferId);

            return true;
        });
    }

    /**
     * The expense of a bank account that this payment, read from the statement of the card,
     * would take along when imported (see joinExpense): shown for the person to confirm.
     *
     * @param  list<int>  $except  expenses already taken by other lines of the same statement
     */
    public function joinableExpense(Account $card, StatementLine $line, array $except = []): ?Transaction
    {
        if ($card->billingCycle() === null || $line->amount->isNegative() || ! $this->paysInvoice($card, TransactionType::Income, $line->description)) {
            return null;
        }

        return $this->expenseToJoin($card, $line, except: $except);
    }

    /**
     * Another expense of a bank account this payment of a card may be, once the person said it
     * is none of the ones in $except: two of the same amount around the date (the power bill
     * debited on the same day) leave the matcher only its best guess.
     *
     * @param  list<int>  $except
     * @param  list<int>|null  $among  only these, when given
     */
    public function anotherExpenseFor(Transaction $credit, array $except, ?array $among = null): ?Transaction
    {
        $credit->loadMissing('account');

        if (! $credit->account->isCreditCard()) {
            return null;
        }

        $line = new StatementLine(CarbonImmutable::parse($credit->occurred_on), $credit->amount, $credit->description);

        return $this->expenseToJoin($credit->account, $line, except: $except, among: $among);
    }

    /**
     * @param  list<int>  $except
     * @param  list<int>|null  $among
     */
    private function expenseToJoin(Account $card, StatementLine $line, array $except = [], bool $lock = false, ?int $only = null, ?array $among = null): ?Transaction
    {
        if ($among === []) {
            return null;
        }

        $expenses = CardPayments::near(Transaction::query(), $line->date)
            ->where('user_id', $card->user_id)
            ->where('type', TransactionType::Expense)
            ->where('paid', true)
            ->where('amount', -$line->amount->cents)
            // Typed in by hand, it is what the person says it is.
            ->whereNotNull('import_key')
            ->whereHas('account', fn ($query) => $query->where('type', '!=', AccountType::CreditCard))
            ->whereKeyNot($except)
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->when($among !== null, fn ($query) => $query->whereKey($among))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        return CardPayments::expenseOf($card, $line, $expenses);
    }

    /**
     * An entry becomes one side of a transfer, on the invoice it already paid. A credit of the
     * card stays marked as a payment, which tells it from a side written here (see unmarkCardPayment).
     * Its category is kept aside, to come back if the person takes the payment back.
     */
    private function becomeLeg(Transaction $transaction, string $transferId): void
    {
        $transaction->category_before_join_id = $transaction->category_id;
        $transaction->category()->dissociate();
        $transaction->forceFill(['type' => TransactionType::Transfer, 'transfer_id' => $transferId])->save();

        // Joined, here or by hand: a pair a sync left waiting is settled, also if undone later.
        PendingCardJoin::query()->where('credit_id', $transaction->id)->orWhere('expense_id', $transaction->id)->delete();
    }

    /**
     * A payment the person recorded shows up in the statement: it takes the line's import
     * key, so that this line is never imported again. Scheduled, it has now happened.
     */
    public function confirmPayment(Account $account, int $legId, ImportBatch $batch, string $key): void
    {
        $leg = Transaction::query()->where('account_id', $account->id)->whereNotNull('transfer_id')->whereNull('import_key')->lockForUpdate()->find($legId);

        if ($leg === null) {
            return;
        }

        $leg->forceFill(['import_key' => $key, 'import_batch_id' => $batch->id])->save();
        Transaction::query()->where('transfer_id', $leg->transfer_id)->update(['paid' => true]);
    }

    /**
     * Points the payments read from statements at the invoices they paid: the one that owed
     * exactly that much (the latest, when several did), else the oldest still owing, as
     * paymentInvoice() does for payments typed in.
     *
     * Statements come in any order, and one is where the payment of the month before is. So
     * every import also looks at the payments that found nothing to pay until now, the ones
     * still on the invoice that was open on their date: the purchases may have just arrived.
     * Without the exact amount, one of those only goes to the invoice right before, or it
     * would pay an old month while the statement of its own is yet to come.
     *
     * @param  list<string>  $new  import keys of the payments that came in this import
     */
    private function settlePayments(Account $card, array $new): void
    {
        $waiting = Transaction::query()
            ->where('account_id', $card->id)
            ->where('amount', '>', 0)
            ->where('paid', true)
            // Typed in by someone, it is already where that person (or this ledger) put it.
            ->whereNull('created_by')
            ->where(fn ($query) => $query->where('invoice_payment', true)->orWhere('type', TransactionType::Transfer))
            ->with('invoice')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (Transaction $payment): bool => $payment->invoice !== null && $payment->invoice->closing_on->gt($payment->occurred_on));

        if ($waiting->isEmpty()) {
            return;
        }

        // What each invoice owes without counting the waiting payments, oldest first.
        $closing = [];
        $months = [];
        $owed = [];
        $carried = 0;

        foreach (InvoiceSummary::forCard($card) as $summary) {
            $id = $summary->invoice->id;
            $aside = (int) $waiting->where('invoice_id', $id)->sum(fn (Transaction $payment): int => $payment->amount->cents);
            $balance = $summary->total->cents - $summary->paid->cents + $aside - $carried;
            $carried = max(0, -$balance);
            $owed[$id] = max(0, $balance);
            $closing[$id] = $summary->invoice->closing_on;
            $months[$summary->invoice->reference_month->format('Y-m')] = $id;
        }

        $owing = function (Transaction $payment) use (&$owed, $closing): array {
            return array_filter(
                $owed,
                fn (int $cents, int $id): bool => $cents > 0 && $closing[$id]->lte($payment->occurred_on),
                ARRAY_FILTER_USE_BOTH,
            );
        };

        $rest = [];

        foreach ($waiting as $payment) {
            $exact = array_keys($owing($payment), $payment->amount->cents, true);

            if ($exact === []) {
                $rest[] = $payment;

                continue;
            }

            $invoice = $exact[array_key_last($exact)];
            $owed[$invoice] = 0;
            $payment->forceFill(['invoice_id' => $invoice])->save();
        }

        foreach ($rest as $payment) {
            $own = (int) $payment->invoice_id;
            $candidates = $owing($payment);

            if (! in_array($payment->import_key, $new, true)) {
                $before = $months[CarbonImmutable::parse((string) array_search($own, $months, true).'-01')->subMonth()->format('Y-m')] ?? null;
                $candidates = array_intersect_key($candidates, [(int) $before => true]);
            }

            $invoice = array_key_first($candidates) ?? $own;
            $left = $payment->amount->cents;
            $reached = false;

            // Paying more than it owed is credit for the next ones.
            foreach ($owed as $id => $cents) {
                $reached = $reached || $id === $invoice;
                $used = $reached ? min($left, $cents) : 0;
                $owed[$id] -= $used;
                $left -= $used;
            }

            $payment->forceFill(['invoice_id' => $invoice])->save();
        }
    }

    /**
     * Writes the occurrences of a recurring entry as pending transactions. The unique
     * index on (recurring_id, occurred_on) makes it safe to run twice for the same dates.
     * Returns how many were written.
     *
     * @param  list<CarbonImmutable>  $dates
     */
    public function recur(RecurringTransaction $recurring, Account $account, array $dates): int
    {
        if ($account->id !== $recurring->account_id || $account->isArchived()) {
            throw InvalidEntry::archivedAccount();
        }

        $cycle = $account->billingCycle();
        $now = now();
        $rows = [];

        foreach ($dates as $date) {
            $rows[] = [
                'user_id' => $recurring->user_id,
                'account_id' => $account->id,
                'category_id' => $recurring->category_id,
                'type' => $recurring->type->value,
                'amount' => $recurring->type === TransactionType::Expense ? -$recurring->amount->cents : $recurring->amount->cents,
                'occurred_on' => $date->toDateString(),
                'description' => $recurring->description,
                'paid' => false,
                'recurring_id' => $recurring->id,
                'invoice_payment' => $this->paysInvoice($account, $recurring->type, $recurring->description),
                'invoice_id' => $cycle === null ? null : $this->invoice($account, $cycle, $cycle->invoiceMonthFor($date))->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $written = 0;

        // In blocks, so a long weekly back-fill stays well under the driver's bind limit.
        foreach (array_chunk($rows, 500) as $block) {
            $written += Transaction::query()->insertOrIgnore($block);
        }

        return $written;
    }

    /**
     * A credit card purchase, in one payment or split into instalments. Each instalment
     * goes on the next invoice; cents that do not split evenly go on the first one
     * (R$ 100,00 in 3 → 33,34 + 33,33 + 33,33). The whole amount counts against the
     * limit right away, as banks do.
     *
     * @return list<Transaction> the instalments, in order
     */
    public function purchase(User $user, Entry $entry, int $installments = 1): array
    {
        if ($entry->type !== TransactionType::Expense) {
            throw InvalidEntry::notACreditCard();
        }

        if ($entry->amount->isZero() || $entry->amount->isNegative()) {
            throw InvalidEntry::nonPositiveAmount();
        }

        self::guardMagnitude($entry->amount);

        if ($installments < 1 || $installments > self::MAX_INSTALLMENTS || $entry->amount->cents < $installments) {
            throw InvalidEntry::invalidInstallments(self::MAX_INSTALLMENTS);
        }

        $card = $this->account($user, $entry->accountId, 'accountId', null);
        $cycle = $card->billingCycle() ?? throw InvalidEntry::notACreditCard();
        $category = $this->category($user, $entry);
        $key = $entry->submissionKey;

        if ($key !== null && ($submitted = $this->submitted($user, $key)) !== null) {
            return $this->purchaseOf($submitted);
        }

        $write = fn (): array => DB::transaction(function () use ($user, $entry, $installments, $card, $cycle, $category, $key): array {
            $group = $installments > 1 ? (string) Str::uuid() : null;
            $share = intdiv($entry->amount->cents, $installments);
            $firstInvoice = $cycle->invoiceMonthFor($entry->occurredOn);
            $suffixed = fn (int $n): string => $installments > 1
                ? mb_substr($entry->description, 0, 140 - strlen(" ({$n}/{$installments})"))." ({$n}/{$installments})"
                : $entry->description;

            $written = [];

            for ($n = 1; $n <= $installments; $n++) {
                $cents = $n === 1 ? $entry->amount->cents - $share * ($installments - 1) : $share;

                $transaction = new Transaction;
                $transaction->user()->associate($user);
                $transaction->created_by = $user->id;
                $transaction->account()->associate($card);
                $transaction->category()->associate($category);
                $transaction->invoice()->associate($this->invoice($card, $cycle, $firstInvoice->addMonthsNoOverflow($n - 1)));
                $transaction->forceFill([
                    // One per purchase: the unique index refuses the same form sent twice.
                    'submission_key' => $n === 1 ? $key : null,
                    'installment_group' => $group,
                    'installment_number' => $group !== null ? $n : null,
                    'installment_count' => $group !== null ? $installments : null,
                ]);
                $transaction->fill([
                    'type' => TransactionType::Expense,
                    'amount' => Money::fromCents(-$cents),
                    'occurred_on' => $entry->occurredOn->addMonthsNoOverflow($n - 1),
                    'description' => $suffixed($n),
                    'paid' => true,
                ])->save();

                $written[] = $transaction;
            }

            $this->expensesRecorded($user->id, array_map(fn (Transaction $t): CarbonImmutable => CarbonImmutable::parse($t->occurred_on), $written));

            return $written;
        });

        try {
            return $write();
        } catch (UniqueConstraintViolationException $e) {
            // The same form sent twice at once: the other request recorded it.
            $submitted = $key !== null ? $this->submitted($user, $key) : null;

            return $submitted !== null ? $this->purchaseOf($submitted) : throw $e;
        }
    }

    /**
     * Every instalment of the purchase a transaction belongs to, in order.
     *
     * @return list<Transaction>
     */
    private function purchaseOf(Transaction $transaction): array
    {
        return $transaction->installment_group === null ? [$transaction] : array_values(Transaction::query()
            ->where('user_id', $transaction->user_id)
            ->where('installment_group', $transaction->installment_group)
            ->orderBy('installment_number')
            ->get()
            ->all());
    }

    /**
     * Refunds a card purchase made in instalments, as card issuers do: instalments not
     * billed yet (on invoices still open or in the future) are cancelled, and the ones
     * already billed come back as one credit on the invoice open today, in the purchase's
     * category so budgets and reports see the money returned. Running it again for the
     * same purchase changes nothing. The credit is recorded as made by $actor (who
     * clicked "Estornar"), the purchase's owner when not given. With $creditBilled false
     * only the unbilled instalments are cancelled (for purchases from before this rule,
     * whose credit the person may already have typed in by hand).
     */
    public function refundInstallments(Transaction $transaction, ?User $actor = null, bool $creditBilled = true): Refund
    {
        if (! $transaction->isInstallment()) {
            return new Refund(0, Money::zero());
        }

        return DB::transaction(function () use ($transaction, $actor, $creditBilled): Refund {
            $group = (string) $transaction->installment_group;
            $today = CarbonImmutable::today();

            // Two refunds of the same purchase at once wait for each other here.
            Transaction::query()->where('installment_group', $group)->lockForUpdate()->pluck('id');

            $cancelled = Transaction::query()
                ->where('installment_group', $group)
                ->whereHas('invoice', fn ($query) => $query->whereDate('closing_on', '>', $today))
                ->delete();

            if (! $creditBilled || Transaction::query()->where('refund_of', $group)->exists()) {
                return new Refund($cancelled, Money::zero());
            }

            $billed = Transaction::query()->where('installment_group', $group)->orderBy('installment_number')->get();

            if ($billed->isEmpty()) {
                return new Refund($cancelled, Money::zero());
            }

            /** @var Transaction $first */
            $first = $billed->first();
            $card = Account::query()->findOrFail($first->account_id);
            $cycle = $card->billingCycle() ?? throw InvalidEntry::notACreditCard();
            $credit = Money::fromCents(-(int) $billed->sum(fn (Transaction $t): int => $t->amount->cents));
            $base = (string) preg_replace('/ \(\d+\/\d+\)$/', '', $first->description);

            $refund = new Transaction;
            $refund->user()->associate($first->user_id);
            $refund->created_by = $actor->id ?? $first->user_id;
            $refund->account()->associate($card);
            $refund->category()->associate($first->category_id);
            $refund->invoice()->associate($this->invoice($card, $cycle, $cycle->invoiceMonthFor($today)));
            $refund->forceFill(['refund_of' => $group]);
            $refund->fill([
                // An expense with a positive amount: it lowers the invoice and the month's spending.
                'type' => TransactionType::Expense,
                'amount' => $credit,
                'occurred_on' => $today,
                'description' => mb_substr('Estorno: '.$base, 0, 140),
                'paid' => true,
            ])->save();

            return new Refund($cancelled, $credit, $refund->invoice);
        });
    }

    /**
     * Purchases recorded before refunds started crediting billed instalments
     * (config cards.refund_credit_since): the person may have typed that credit in by
     * hand, so refunding asks before crediting again. False once credited.
     */
    public function refundNeedsConfirmation(Transaction $transaction): bool
    {
        if (! $transaction->isInstallment()) {
            return false;
        }

        $group = (string) $transaction->installment_group;
        $since = CarbonImmutable::parse((string) config('cards.refund_credit_since'));

        return Transaction::query()->where('installment_group', $group)->where('created_at', '<', $since)->exists()
            && Transaction::query()->where('installment_group', $group)
                ->whereHas('invoice', fn ($query) => $query->whereDate('closing_on', '<=', CarbonImmutable::today()))
                ->exists()
            && ! Transaction::query()->where('refund_of', $group)->exists();
    }

    /**
     * Pays (part of) an invoice with a transfer from another account; the card leg points
     * to the invoice so its status can be derived.
     */
    public function payInvoice(User $user, CreditCardInvoice $invoice, Entry $entry): Transaction
    {
        if ($invoice->user_id !== $user->id) {
            throw InvalidEntry::unknownAccount();
        }

        if ($entry->accountId === $invoice->account_id) {
            throw InvalidEntry::notAnInvoiceAccount();
        }

        return $this->save($user, new Entry(
            type: TransactionType::Transfer,
            amount: $entry->amount,
            occurredOn: $entry->occurredOn,
            description: $entry->description,
            accountId: $entry->accountId,
            paid: true,
            toAccountId: $invoice->account_id,
            invoiceId: $invoice->id,
            submissionKey: $entry->submissionKey,
        ));
    }

    public function delete(Transaction $transaction): void
    {
        if ($transaction->isInstallment()) {
            throw InvalidEntry::installmentLocked();
        }

        DB::transaction(function () use ($transaction): void {
            $entries = fn () => $transaction->transfer_id !== null
                ? Transaction::query()->where('transfer_id', $transaction->transfer_id)
                : Transaction::query()->whereKey($transaction->id);

            // Deleted is deleted: the next sync or statement would bring an imported entry back.
            foreach ($entries()->whereNotNull('import_key')->get(['account_id', 'import_key', 'import_batch_id']) as $imported) {
                DB::table('dismissed_imports')->insertOrIgnore($imported->only('account_id', 'import_key', 'import_batch_id'));
            }

            $entries()->delete();
        });
    }

    /**
     * Marks the entry (both legs, for a transfer) as paid or pending.
     */
    public function setPaid(Transaction $transaction, bool $paid): void
    {
        // A refund credit is money the card issuer already gave back: never "pending".
        if (! $paid && $transaction->isRefundCredit()) {
            throw InvalidEntry::refundAlwaysPaid();
        }

        $query = $transaction->transfer_id !== null
            ? Transaction::query()->where('transfer_id', $transaction->transfer_id)
            : Transaction::query()->whereKey($transaction->id);

        $query->update(['paid' => $paid]);

        if ($paid && $transaction->type === TransactionType::Expense) {
            $this->expensesRecorded($transaction->user_id, [CarbonImmutable::parse($transaction->occurred_on)]);
        }
    }

    /**
     * Both legs of a transfer, origin first.
     *
     * @return array{0: Transaction, 1: Transaction}
     */
    public function legs(Transaction $transaction): array
    {
        $legs = Transaction::query()
            ->where('transfer_id', $transaction->transfer_id)
            ->orderBy('amount')
            ->get();

        if ($legs->count() !== 2) {
            throw new LogicException("Transfer [{$transaction->transfer_id}] must have exactly two legs.");
        }

        return [$legs[0], $legs[1]];
    }

    /**
     * Lets budgets of the touched months check their thresholds once the write commits.
     *
     * @param  array<array-key, CarbonImmutable>  $dates
     */
    private function expensesRecorded(int $userId, array $dates): void
    {
        $months = array_values(array_unique(array_map(fn (CarbonImmutable $date): string => $date->startOfMonth()->toDateString(), $dates)));

        if ($months !== []) {
            ExpensesRecorded::dispatch($userId, $months);
        }
    }

    /** A credit on a card that pays its invoice, rather than one giving a purchase back. */
    private function paysInvoice(Account $account, TransactionType $type, string $description): bool
    {
        return $account->type === AccountType::CreditCard && $type === TransactionType::Income && Text::isInvoicePayment($description);
    }

    private function writeSingle(User $user, Entry $entry, ?Transaction $existing, User $actor): Transaction
    {
        $account = $this->account($user, $entry->accountId, 'accountId', $existing?->account_id);
        $category = $this->category($user, $entry);

        $transaction = $existing ?? new Transaction;

        // Told from a refund once, when written: renaming a payment does not change what it is,
        // and correcting its date leaves it on the invoice it paid.
        $sameEntry = $transaction->exists && $transaction->account_id === $account->id && $transaction->type === $entry->type;
        $paysInvoice = $sameEntry ? $transaction->invoice_payment : $this->paysInvoice($account, $entry->type, $entry->description);
        $keepsInvoice = $sameEntry && $paysInvoice && $transaction->invoice_id !== null;

        $transaction->user()->associate($user);

        if (! $transaction->exists) {
            $transaction->created_by = $actor->id;
        }

        $transaction->account()->associate($account);
        $transaction->category()->associate($category);
        $cycle = $account->billingCycle();

        if (! $keepsInvoice || $cycle === null) {
            $transaction->invoice()->associate($cycle !== null ? $this->invoice($account, $cycle, $cycle->invoiceMonthFor($entry->occurredOn)) : null);
        }

        $transaction->forceFill(['invoice_payment' => $paysInvoice]);
        $transaction->fill([
            'type' => $entry->type,
            'amount' => $entry->type === TransactionType::Expense ? $entry->amount->negate() : $entry->amount,
            'occurred_on' => $entry->occurredOn,
            'description' => $entry->description,
            'paid' => $entry->paid,
        ]);

        // Moved to another date, an occurrence is no longer the one its recurrence owns.
        if ($transaction->recurring_id !== null && $transaction->isDirty('occurred_on')) {
            $transaction->recurring_id = null;
        }

        $transaction->save();

        return $transaction;
    }

    private function writeTransfer(User $user, Entry $entry, ?Transaction $existing, User $actor): Transaction
    {
        [$out, $in] = $existing !== null ? $this->legs($existing) : [new Transaction, new Transaction];

        if ($entry->toAccountId === null) {
            throw InvalidEntry::missingDestination();
        }

        if ($entry->toAccountId === $entry->accountId) {
            throw InvalidEntry::sameAccount();
        }

        $from = $this->account($user, $entry->accountId, 'accountId', $out->exists ? $out->account_id : null);
        $to = $this->account($user, $entry->toAccountId, 'toAccountId', $in->exists ? $in->account_id : null);
        $invoice = $this->paymentInvoice($to, $entry, $in);
        $transferId = $existing->transfer_id ?? (string) Str::uuid();

        foreach ([$out, $in] as $leg) {
            if (! $leg->exists) {
                $leg->created_by = $actor->id;
            }
        }

        // The person chose the invoice of an imported payment: the next import leaves it there.
        if ($in->exists && $entry->invoiceId !== null && $entry->invoiceId !== $in->invoice_id) {
            $in->created_by ??= $actor->id;
        }

        $this->writeLeg($out, $user, $from, $entry->amount->negate(), $entry, $transferId);
        $this->writeLeg($in, $user, $to, $entry->amount, $entry, $transferId, $invoice);

        return $out;
    }

    /**
     * Money going into a credit card pays one of its invoices, so the invoice shows as
     * paid. The one chosen, else the one it already pays, else the oldest invoice closed
     * by the payment date that still has something to pay, else the invoice open on
     * that date (paying ahead). Null when the destination is not a card.
     */
    private function paymentInvoice(Account $to, Entry $entry, Transaction $in): ?CreditCardInvoice
    {
        $cycle = $to->billingCycle();

        if ($cycle === null) {
            if ($entry->invoiceId !== null) {
                throw InvalidEntry::unknownInvoice();
            }

            return null;
        }

        if ($entry->invoiceId !== null) {
            $chosen = CreditCardInvoice::query()->where('account_id', $to->id)->find($entry->invoiceId)
                ?? throw InvalidEntry::unknownInvoice();

            // A new payment (or one moved here) cannot go to an invoice with nothing left
            // to pay; editing the payment that already settles it is fine.
            $alreadyPaysIt = $in->exists && $in->invoice_id === $chosen->id;

            if (! $alreadyPaysIt && $this->isSettled($to, $chosen)) {
                throw InvalidEntry::invoiceAlreadyPaid();
            }

            return $chosen;
        }

        if ($in->exists && $in->account_id === $to->id) {
            // Editing a payment keeps its invoice; one recorded before payments were linked
            // to invoices (none) stays unlinked unless an invoice is chosen explicitly.
            return $in->invoice_id !== null ? CreditCardInvoice::query()->find($in->invoice_id) : null;
        }

        foreach (InvoiceSummary::forCard($to) as $summary) {
            if ($summary->invoice->closing_on->lte($entry->occurredOn) && ! $summary->remaining()->isZero()) {
                return $summary->invoice;
            }
        }

        return $this->invoice($to, $cycle, $cycle->invoiceMonthFor($entry->occurredOn));
    }

    /** Closed and with nothing left to pay, the credit carried from earlier invoices included. */
    private function isSettled(Account $card, CreditCardInvoice $invoice): bool
    {
        foreach (InvoiceSummary::forCard($card) as $summary) {
            if ($summary->invoice->is($invoice)) {
                return $summary->status() === InvoiceStatus::Paid;
            }
        }

        return false;
    }

    private function writeLeg(Transaction $leg, User $user, Account $account, Money $amount, Entry $entry, string $transferId, ?CreditCardInvoice $invoice = null): void
    {
        // An invoice payment leg moved to another account no longer pays that card's invoice.
        if ($leg->invoice_id !== null
            && (int) CreditCardInvoice::query()->whereKey($leg->invoice_id)->value('account_id') !== $account->id) {
            $leg->invoice()->dissociate();
        }

        if ($invoice !== null) {
            $leg->invoice()->associate($invoice);
        }

        $leg->user()->associate($user);
        $leg->account()->associate($account);
        $leg->category()->dissociate();
        $leg->transfer_id = $transferId;
        $leg->fill([
            'type' => TransactionType::Transfer,
            'amount' => $amount,
            'occurred_on' => $entry->occurredOn,
            'description' => $entry->description,
            'paid' => $entry->paid,
        ])->save();
    }

    /**
     * One entry is capped well below what Money can hold, so no user (or family member
     * writing to a shared account) can push a balance past the representable range.
     */
    public static function guardMagnitude(Money $amount): void
    {
        if (abs($amount->cents) > self::MAX_ENTRY_CENTS) {
            throw InvalidEntry::amountTooLarge();
        }
    }

    /**
     * The card's invoice for that month, created on first use. The unique index decides
     * if two requests create it at once.
     */
    private function invoice(Account $card, BillingCycle $cycle, CarbonImmutable $month): CreditCardInvoice
    {
        // Ownership columns stay out of $fillable; this is the one place that sets them.
        return CreditCardInvoice::unguarded(fn (): CreditCardInvoice => CreditCardInvoice::query()->firstOrCreate(
            ['account_id' => $card->id, 'reference_month' => $month->toDateString()],
            ['user_id' => $card->user_id, 'closing_on' => $cycle->closingOn($month)->toDateString(), 'due_on' => $cycle->dueOn($month)->toDateString()],
        ));
    }

    /**
     * The user's account; archived ones are refused unless the transaction already lives there.
     */
    private function account(User $user, int $id, string $field, ?int $current): Account
    {
        $account = $user->accounts()->find($id) ?? throw InvalidEntry::unknownAccount($field);

        if ($account->isArchived() && $account->id !== $current) {
            throw InvalidEntry::archivedAccount($field);
        }

        return $account;
    }

    private function category(User $user, Entry $entry): ?Category
    {
        if ($entry->categoryId === null) {
            return null;
        }

        $category = $user->categories()->find($entry->categoryId) ?? throw InvalidEntry::unknownCategory();
        $expected = $entry->type->categoryKind();

        if ($category->kind !== $expected) {
            throw InvalidEntry::categoryKindMismatch(mb_strtolower((string) $expected?->label()));
        }

        return $category;
    }
}
