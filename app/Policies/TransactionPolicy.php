<?php

namespace App\Policies;

use App\Households\HouseholdAccess;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Personal data: only the owner sees or changes it, and anyone else gets a 404
 * so the response does not even confirm that the record exists.
 */
class TransactionPolicy
{
    public function __construct(private readonly HouseholdAccess $access) {}

    public function view(User $user, Transaction $model): Response
    {
        return $this->owns($user, $model);
    }

    public function update(User $user, Transaction $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Transaction $model): Response
    {
        return $this->owns($user, $model);
    }

    /**
     * Removing an entry from a shared account: see HouseholdAccess::deleteDecision().
     */
    public function deleteShared(User $user, Transaction $model): Response
    {
        if ($model->user_id === $user->id) {
            return Response::allow();
        }

        $account = Account::query()->find($model->account_id);

        return $this->access->deleteDecision($user, $model, $account !== null ? $this->access->roleOver($user, $account) : null);
    }

    private function owns(User $user, Transaction $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
