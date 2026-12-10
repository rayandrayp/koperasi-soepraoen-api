<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value]);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    public function update(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    /**
     * Kartu stok dan penyesuaian stok.
     */
    public function manageStock(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }
}
