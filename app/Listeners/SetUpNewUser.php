<?php

namespace App\Listeners;

use App\Actions\CreateDefaultCategories;
use App\Models\User;
use Illuminate\Auth\Events\Registered;

class SetUpNewUser
{
    public function __construct(private readonly CreateDefaultCategories $createDefaultCategories) {}

    public function handle(Registered $event): void
    {
        if ($event->user instanceof User) {
            $this->createDefaultCategories->handle($event->user);
        }
    }
}
