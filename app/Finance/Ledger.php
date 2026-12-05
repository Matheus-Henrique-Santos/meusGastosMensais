<?php

namespace App\Finance;

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Import\StatementLine;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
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
    /**
     * Records a new entry, or changes an existing one, and returns the transaction the
     * user sees (for a transfer: the leg leaving the origin account).
     */
    public function save(User $user, Entry $entry, ?Transaction $existing = null): Transaction
    {
        if ($existing !== null && $existing->isTransfer() !== ($entry->type === TransactionType::Transfer)) {
            throw InvalidEntry::typeChange();
        }

        if ($entry->amount->isZero() || $entry->amount->isNegative()) {
            throw InvalidEntry::nonPositiveAmount();
        }

        return DB::transaction(fn (): Transaction => $entry->type === TransactionType::Transfer
            ? $this->writeTransfer($user, $entry, $existing)
            : $this->writeSingle($user, $entry, $existing));
    }

    /**
     * Writes imported statement lines as paid income/expense entries of one account,
     * skipping any whose import key the account already has. Returns how many were written.
     *
     * @param  array<string, StatementLine>  $lines  keyed by import key
     * @param  array<string, int>  $categories  category id by import key (from the person's rules)
     */
    public function import(User $user, Account $account, ImportBatch $batch, array $lines, array $categories = []): int
    {
        if ($account->user_id !== $user->id) {
            throw InvalidEntry::unknownAccount();
        }

        if ($account->isArchived()) {
            throw InvalidEntry::archivedAccount();
        }

        $now = now();
        $rows = [];
        $owned = $user->categories()->whereKey(array_unique($categories))->get(['id', 'kind'])->keyBy('id');

        foreach ($lines as $key => $line) {
            if ($line->amount->isZero()) {
                continue;
            }

            $category = $categories[$key] ?? null;
            $kind = $line->amount->isNegative() ? CategoryKind::Expense : CategoryKind::Income;

            if ($category !== null && $owned->get($category)?->kind !== $kind) {
                throw InvalidEntry::unknownCategory();
            }

            $rows[] = [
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
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $written = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $written += Transaction::query()->insertOrIgnore($chunk);
        }

        return $written;
    }

    public function delete(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $transaction->transfer_id !== null
                ? Transaction::query()->where('transfer_id', $transaction->transfer_id)->delete()
                : $transaction->delete();
        });
    }

    /**
     * Marks the entry (both legs, for a transfer) as paid or pending.
     */
    public function setPaid(Transaction $transaction, bool $paid): void
    {
        $query = $transaction->transfer_id !== null
            ? Transaction::query()->where('transfer_id', $transaction->transfer_id)
            : Transaction::query()->whereKey($transaction->id);

        $query->update(['paid' => $paid]);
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

    private function writeSingle(User $user, Entry $entry, ?Transaction $existing): Transaction
    {
        $account = $this->account($user, $entry->accountId, 'accountId', $existing?->account_id);
        $category = $this->category($user, $entry);

        $transaction = $existing ?? new Transaction;
        $transaction->user()->associate($user);
        $transaction->account()->associate($account);
        $transaction->category()->associate($category);
        $transaction->fill([
            'type' => $entry->type,
            'amount' => $entry->type === TransactionType::Expense ? $entry->amount->negate() : $entry->amount,
            'occurred_on' => $entry->occurredOn,
            'description' => $entry->description,
            'paid' => $entry->paid,
        ])->save();

        return $transaction;
    }

    private function writeTransfer(User $user, Entry $entry, ?Transaction $existing): Transaction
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
        $transferId = $existing->transfer_id ?? (string) Str::uuid();

        $this->writeLeg($out, $user, $from, $entry->amount->negate(), $entry, $transferId);
        $this->writeLeg($in, $user, $to, $entry->amount, $entry, $transferId);

        return $out;
    }

    private function writeLeg(Transaction $leg, User $user, Account $account, Money $amount, Entry $entry, string $transferId): void
    {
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
