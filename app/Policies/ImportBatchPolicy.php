<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

class ImportBatchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    public function view(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    public function update(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }
}
