<?php

namespace App\Models;

use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The payment of a card invoice and the expense of a bank account it seems to be, matched by
 * a sync of either account: waiting for the person to join them into one transfer or leave
 * them apart.
 *
 * @property int $id
 * @property int $bank_connection_id
 * @property int $credit_id
 * @property int $expense_id
 * @property Carbon|null $dismissed_at left apart by the person: kept so that it is never offered again
 * @property Carbon $created_at
 * @property-read BankConnection $connection
 * @property-read Transaction $credit
 * @property-read Transaction $expense
 */
class PendingCardJoin extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<BankConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'credit_id');
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'expense_id');
    }

    /**
     * Only the ones that can still be joined: left apart, or joined or changed by hand
     * meanwhile, there is nothing left to confirm.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query
            ->whereNull('dismissed_at')
            ->whereHas('credit', fn ($query) => $query->whereNull('transfer_id')->where('type', TransactionType::Income))
            ->whereHas('expense', fn ($query) => $query->whereNull('transfer_id')->where('type', TransactionType::Expense));
    }

    /**
     * The entries of one side (credit_id or expense_id) that some pair of this person still waits
     * with: a sync must not offer one of them with another entry too, or joining either pair would
     * take the other's along without a word.
     *
     * @param  'credit_id'|'expense_id'  $side
     * @return list<int>
     */
    public static function taken(int $userId, string $side): array
    {
        return array_values(array_map(intval(...), self::query()
            ->open()
            ->whereIn('bank_connection_id', BankConnection::query()->select('id')->where('user_id', $userId))
            ->distinct()
            ->pluck($side)
            ->all()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'dismissed_at' => 'datetime'];
    }
}
