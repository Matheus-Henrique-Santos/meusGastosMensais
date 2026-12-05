<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Enums\CategoryKind;
use App\Import\Text;
use App\Support\Money;
use Database\Factories\CategorizationRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Descriptions containing X (in account Y, between A and B) go to category Z."
 * A rule only categorises entries of its category's kind: an expense rule never
 * touches money coming in.
 *
 * @property int $id
 * @property int $user_id
 * @property int $category_id
 * @property int|null $account_id
 * @property string $contains
 * @property Money|null $min_amount
 * @property Money|null $max_amount
 * @property int $priority
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Category $category
 * @property-read Account|null $account
 */
class CategorizationRule extends Model
{
    /** @use HasFactory<CategorizationRuleFactory> */
    use HasFactory;

    protected $fillable = ['contains', 'min_amount', 'max_amount', 'priority'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Whether a signed amount with this (already normalised) description and account matches.
     * The category's kind must already be loaded by the caller.
     */
    public function matches(string $normalizedDescription, Money $amount, int $accountId): bool
    {
        $positive = ! $amount->isNegative();
        $absolute = $positive ? $amount->cents : -$amount->cents;

        return ($this->category->kind === CategoryKind::Income) === $positive
            && ($this->account_id === null || $this->account_id === $accountId)
            && ($this->min_amount === null || $absolute >= $this->min_amount->cents)
            && ($this->max_amount === null || $absolute <= $this->max_amount->cents)
            && str_contains($normalizedDescription, Text::normalize($this->contains));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_amount' => AsMoney::class,
            'max_amount' => AsMoney::class,
            'priority' => 'integer',
        ];
    }
}
