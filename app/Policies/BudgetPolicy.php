<?php

namespace App\Policies;

use App\Models\Budget;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class BudgetPolicy
{
    public function update(User $user, Budget $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Budget $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, Budget $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
