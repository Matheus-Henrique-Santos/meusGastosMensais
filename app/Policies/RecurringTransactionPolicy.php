<?php

namespace App\Policies;

use App\Models\RecurringTransaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RecurringTransactionPolicy
{
    public function update(User $user, RecurringTransaction $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, RecurringTransaction $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, RecurringTransaction $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
