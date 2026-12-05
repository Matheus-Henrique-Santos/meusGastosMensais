<?php

namespace App\Households;

use App\Enums\HouseholdRole;
use App\Models\Account;
use App\Models\HouseholdMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a person can reach through their household. Membership is read on every check,
 * so leaving or being removed takes effect on the very next request.
 */
class HouseholdAccess
{
    /**
     * The person's role over an account shared with their household; null when it is
     * not shared with them (their own accounts are not "shared" with themselves).
     */
    public function roleOver(User $user, Account $account): ?HouseholdRole
    {
        if ($account->household_id === null || $account->user_id === $user->id) {
            return null;
        }

        return HouseholdMember::query()
            ->where('user_id', $user->id)
            ->where('household_id', $account->household_id)
            ->first(['id', 'role'])
            ?->role;
    }

    public function membership(User $user): ?HouseholdMember
    {
        return HouseholdMember::query()->where('user_id', $user->id)->first();
    }

    /**
     * Accounts other people of the household shared, active ones first by name.
     *
     * @return Builder<Account>
     */
    public function sharedWith(User $user): Builder
    {
        return Account::query()
            ->whereIn('household_id', HouseholdMember::query()->select('household_id')->where('user_id', $user->id))
            ->where('user_id', '!=', $user->id)
            ->orderByRaw('archived_at is not null')
            ->orderBy('name');
    }
}
