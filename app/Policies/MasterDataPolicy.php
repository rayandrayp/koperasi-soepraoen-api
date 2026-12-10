<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Unit kerja, kategori, dan satuan: dibaca admin dan kasir, dikelola admin.
 */
class MasterDataPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value]);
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
