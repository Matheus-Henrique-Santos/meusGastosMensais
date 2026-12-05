<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Enums\AccountType;
use App\Finance\BillingCycle;
use App\Support\Money;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Where money lives: a bank account, a savings account, cash or a credit card.
 * Archived accounts stay in history but leave the pickers and totals.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $household_id
 * @property string $name
 * @property AccountType $type
 * @property Money $opening_balance
 * @property int|null $closing_day
 * @property int|null $due_day
 * @property Money|null $credit_limit
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Household|null $household
 */
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $fillable = ['name', 'type', 'opening_balance', 'closing_day', 'due_day', 'credit_limit'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The household that sees this account, when its owner shared it.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function isShared(): bool
    {
        return $this->household_id !== null;
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * @return HasMany<CreditCardInvoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(CreditCardInvoice::class);
    }

    public function isCreditCard(): bool
    {
        return $this->type === AccountType::CreditCard;
    }

    public function billingCycle(): ?BillingCycle
    {
        return $this->isCreditCard() && $this->closing_day !== null && $this->due_day !== null
            ? new BillingCycle($this->closing_day, $this->due_day)
            : null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'opening_balance' => AsMoney::class,
            'closing_day' => 'integer',
            'due_day' => 'integer',
            'credit_limit' => AsMoney::class,
            'archived_at' => 'datetime',
        ];
    }
}
