<?php

namespace App\Models;

use App\Enums\ConnectionStatus;
use Database\Factories\BankConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The person's consent at an account aggregator. Its external accounts are listed in
 * links; only those linked to one of the person's accounts are synced.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $external_id
 * @property ConnectionStatus $status
 * @property Carbon|null $last_synced_at
 * @property string|null $last_error
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 */
class BankConnection extends Model
{
    /** @use HasFactory<BankConnectionFactory> */
    use HasFactory;

    protected $fillable = ['provider', 'external_id', 'status'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<BankAccountLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(BankAccountLink::class);
    }

    /**
     * @return HasMany<PendingCardJoin, $this>
     */
    public function pendingCardJoins(): HasMany
    {
        return $this->hasMany(PendingCardJoin::class);
    }

    /** Disconnected by the person: it syncs no more, and may leave the list (archived_at). */
    public function isClosed(): bool
    {
        return ! $this->status->syncs();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConnectionStatus::class,
            'last_synced_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }
}
