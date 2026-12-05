<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Personal data: only the owner sees or changes it, and anyone else gets a 404
 * so the response does not even confirm that the record exists.
 */
class CategoryPolicy
{
    public function view(User $user, Category $model): Response
    {
        return $this->owns($user, $model);
    }

    public function update(User $user, Category $model): Response
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Category $model): Response
    {
        return $this->owns($user, $model);
    }

    private function owns(User $user, Category $model): Response
    {
        return $model->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
