<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Personal data: only the owner sees or changes it, and anyone else gets a 404
 * so the response does not even confirm that the record exists.
 */
class TransactionPolicy
{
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

    private function owns(User $user, Transaction $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
