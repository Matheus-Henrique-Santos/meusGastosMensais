<?php

namespace App\Policies;

use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class BankConnectionPolicy
{
    public function update(User $user, BankConnection $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, BankConnection $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, BankConnection $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
