<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $savings_goal_id
 * @property Money $amount
 * @property Carbon $contributed_on
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read SavingsGoal $goal
 */
class SavingsGoalContribution extends Model
{
    protected $fillable = ['amount', 'contributed_on'];

    /**
     * @return BelongsTo<SavingsGoal, $this>
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(SavingsGoal::class, 'savings_goal_id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class,
            'contributed_on' => 'date',
        ];
    }
}
