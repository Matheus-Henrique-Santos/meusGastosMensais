<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One statement file brought into one account, with what happened to its lines.
 *
 * @property int $id
 * @property int $user_id
 * @property int $account_id
 * @property string $filename
 * @property string $format
 * @property int $lines_count
 * @property int $imported_count
 * @property int $skipped_count
 * @property int $payments_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Account $account
 */
class ImportBatch extends Model
{
    protected $fillable = ['filename', 'format', 'lines_count', 'imported_count', 'skipped_count', 'payments_count'];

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
        return $this->hasMany(Transaction::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lines_count' => 'integer',
            'imported_count' => 'integer',
            'skipped_count' => 'integer',
            'payments_count' => 'integer',
        ];
    }
}
