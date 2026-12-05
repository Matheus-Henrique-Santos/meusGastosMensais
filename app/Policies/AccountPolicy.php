<?php

namespace App\Policies;

use App\Households\HouseholdAccess;
use App\Models\Account;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Personal data: only the owner sees or changes it, and anyone else gets a 404
 * so the response does not even confirm that the record exists. Accounts shared with
 * a household are reached only through the household abilities (viewShared, record),
 * so the owner's own screens (cards, imports, connections) stay owner-only.
 */
class AccountPolicy
{
    public function __construct(private readonly HouseholdAccess $access) {}

    public function view(User $user, Account $model): Response
    {
        return $this->owns($user, $model);
    }

    public function update(User $user, Account $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Account $model): Response
    {
        return $this->owns($user, $model);
    }

    /**
     * Seeing the account and its entries: the owner, or anyone of the household it is shared with.
     */
    public function viewShared(User $user, Account $model): Response
    {
        return $model->user_id === $user->id || $this->access->roleOver($user, $model) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Recording income and expenses in it: the owner, or a household member who is not read-only.
     */
    public function record(User $user, Account $model): Response
    {
        if ($model->user_id === $user->id) {
            return $model->isArchived() ? Response::denyWithStatus(403, 'Esta conta está arquivada.') : Response::allow();
        }

        $role = $this->access->roleOver($user, $model);

        return match (true) {
            $role === null => Response::denyAsNotFound(),
            ! $role->canRecord() => Response::denyWithStatus(403, 'Seu acesso a esta conta é somente leitura.'),
            $model->isArchived() => Response::denyWithStatus(403, 'Esta conta está arquivada.'),
            default => Response::allow(),
        };
    }

    private function owns(User $user, Account $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
