<?php

namespace App\Http\Resources\V1;

use App\Enums\HouseholdRole;
use App\Models\Account;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Money is always in integer cents. "access" says how the token's owner reaches the
 * account: as its owner, or through the household (with household_role).
 *
 * @mixin Account
 */
class AccountResource extends JsonResource
{
    public function __construct(Account $account, private readonly Money $balance, private readonly ?HouseholdRole $role = null)
    {
        parent::__construct($account);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'opening_balance' => $this->opening_balance->cents,
            'balance' => $this->balance->cents,
            'credit_card' => $this->isCreditCard() ? [
                'closing_day' => $this->closing_day,
                'due_day' => $this->due_day,
                'limit' => $this->credit_limit?->cents,
            ] : null,
            'archived' => $this->isArchived(),
            'shared' => $this->isShared(),
            'access' => $this->role === null ? 'owner' : 'household',
            'household_role' => $this->role?->value,
        ];
    }
}
