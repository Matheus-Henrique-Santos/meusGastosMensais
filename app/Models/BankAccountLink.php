<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One account at the provider and, once the person chooses, the account of theirs
 * it feeds.
 *
 * @property int $id
 * @property int $bank_connection_id
 * @property string $external_account_id
 * @property string $name
 * @property string $mask
 * @property int|null $account_id
 * @property Carbon|null $synced_through
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read BankConnection $connection
 * @property-read Account|null $account
 */
class BankAccountLink extends Model
{
    protected $fillable = ['external_account_id', 'name', 'mask'];

    /**
     * @return BelongsTo<BankConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'synced_through' => 'date',
        ];
    }
}
