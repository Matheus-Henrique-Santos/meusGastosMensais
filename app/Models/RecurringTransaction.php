<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Enums\Frequency;
use App\Enums\TransactionType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\RecurringTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A fixed bill or income (rent, salary, streaming) that App\Finance\RecurringGenerator
 * turns into pending entries ahead of time.
 *
 * @property int $id
 * @property int $user_id
 * @property int $account_id
 * @property int|null $category_id
 * @property TransactionType $type
 * @property Money $amount
 * @property string $description
 * @property Frequency $frequency
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property Carbon|null $generated_through
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Account $account
 * @property-read Category|null $category
 */
class RecurringTransaction extends Model
{
    /** @use HasFactory<RecurringTransactionFactory> */
    use HasFactory;

    protected $fillable = ['type', 'amount', 'description', 'frequency', 'starts_on', 'ends_on'];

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
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'recurring_id');
    }

    public function anchor(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->starts_on);
    }

    /** The first occurrence on or after the date, if the recurrence has not ended by then. */
    public function nextOn(CarbonImmutable $date): ?CarbonImmutable
    {
        $end = $this->ends_on !== null ? CarbonImmutable::parse($this->ends_on) : $date->addYears(2);

        return $this->frequency->between($this->anchor(), $date->max($this->anchor()), $end)[0] ?? null;
    }

    public function describe(): string
    {
        return $this->frequency->describe($this->anchor());
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => AsMoney::class,
            'frequency' => Frequency::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'generated_through' => 'date',
        ];
    }
}
