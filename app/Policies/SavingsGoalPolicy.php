<?php

namespace App\Policies;

use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class SavingsGoalPolicy
{
    public function update(User $user, SavingsGoal $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, SavingsGoal $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, SavingsGoal $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
