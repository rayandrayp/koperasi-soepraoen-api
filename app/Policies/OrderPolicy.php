<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Order;
use App\Models\User;

/**
 * Staf (kasir/admin) melihat dan memproses semua pesanan; hanya admin yang membatalkan.
 * Anggota hanya mengakses pesanannya sendiri lewat `/me/orders`.
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value]);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function process(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function cancel(User $user, Order $order): bool
    {
        return $user->hasRole(Role::Admin->value);
    }
}
