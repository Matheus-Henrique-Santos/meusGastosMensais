<?php

namespace App\Households;

use App\Enums\HouseholdRole;
use App\Models\Account;
use App\Models\HouseholdMember;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;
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

    /**
     * Same answer as roleOver() from a membership read once, for lists of accounts:
     * one person belongs to at most one household.
     */
    public function roleVia(?HouseholdMember $membership, User $user, Account $account): ?HouseholdRole
    {
        if ($membership === null || $account->household_id === null || $account->user_id === $user->id) {
            return null;
        }

        return $membership->household_id === $account->household_id ? $membership->role : null;
    }

    /**
     * Removing an entry from a shared account, given the person's role over that account:
     * the owner, or the household member who typed it in while they may still record
     * there. Instalments and transfers are the owner's. Pure, so a list can ask it for
     * every row after reading the role once.
     */
    public function deleteDecision(User $user, Transaction $transaction, ?HouseholdRole $role): Response
    {
        if ($transaction->user_id === $user->id) {
            return Response::allow();
        }

        return match (true) {
            $role === null => Response::denyAsNotFound(),
            ! $role->canRecord(), $transaction->created_by !== $user->id => Response::denyWithStatus(403, 'Só quem lançou (ou o dono da conta) pode excluir.'),
            $transaction->isTransfer(), $transaction->isInstallment() => Response::denyWithStatus(403, 'Transferências e parcelas só podem ser alteradas pelo dono da conta.'),
            default => Response::allow(),
        };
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
