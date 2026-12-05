<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One monthly invoice of a credit card. Created the first time something lands on it;
 * its amounts are always derived from the transactions that point to it.
 *
 * @property int $id
 * @property int $user_id
 * @property int $account_id
 * @property Carbon $reference_month
 * @property Carbon $closing_on
 * @property Carbon $due_on
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Account $account
 */
class CreditCardInvoice extends Model
{
    protected $fillable = ['reference_month', 'closing_on', 'due_on'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'invoice_id');
    }

    /** Still taking purchases: today is before the closing day. */
    public function isOpen(): bool
    {
        return today()->lt($this->closing_on);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reference_month' => 'date',
            'closing_on' => 'date',
            'due_on' => 'date',
        ];
    }
}
