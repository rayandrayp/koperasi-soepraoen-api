<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Supplier, pembelian, opname, saldo, top-up potong gaji, simpan pinjam, dan kredit belanja: hanya admin.
 */
class AdminOnlyPolicy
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
