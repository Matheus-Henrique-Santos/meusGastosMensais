<?php

namespace App\Policies;

use App\Models\CategorizationRule;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class CategorizationRulePolicy
{
    public function update(User $user, CategorizationRule $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, CategorizationRule $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, CategorizationRule $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
