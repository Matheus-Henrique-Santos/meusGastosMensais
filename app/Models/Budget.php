<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Support\Money;
use Database\Factories\BudgetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How much the user plans to spend in one expense category in one month. A budget on a
 * parent category also covers its subcategories ("Moradia" includes "Moradia › Aluguel").
 *
 * @property int $id
 * @property int $user_id
 * @property int $category_id
 * @property Carbon $month
 * @property Money $amount
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Category $category
 */
class Budget extends Model
{
    /** @use HasFactory<BudgetFactory> */
    use HasFactory;

    /** Percentages of the planned amount that send an alert, once each per budget. */
    public const THRESHOLDS = [80, 100];

    protected $fillable = ['amount'];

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
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'month' => 'date',
            'amount' => AsMoney::class,
        ];
    }
}
