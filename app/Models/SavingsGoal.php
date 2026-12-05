<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Support\Money;
use Database\Factories\SavingsGoalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something the person is saving for. Progress is derived, never stored: the balance
 * of the linked account, or the contributions recorded by hand (see GoalProgress).
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property Money $target
 * @property Carbon|null $due_on
 * @property int|null $account_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Account|null $account
 */
class SavingsGoal extends Model
{
    /** @use HasFactory<SavingsGoalFactory> */
    use HasFactory;

    protected $fillable = ['name', 'target', 'due_on', 'account_id'];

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
     * @return HasMany<SavingsGoalContribution, $this>
     */
    public function contributions(): HasMany
    {
        return $this->hasMany(SavingsGoalContribution::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'target' => AsMoney::class,
            'due_on' => 'date',
        ];
    }
}
