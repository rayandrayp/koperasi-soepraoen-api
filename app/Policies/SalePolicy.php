<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Sale;
use App\Models\User;

/**
 * Kasir dan admin berjualan dan melihat semua penjualan (retur bisa untuk transaksi kasir lain).
 * Kasir hanya bisa meminta void penjualannya sendiri.
 */
class SalePolicy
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
        return $this->viewAny($user);
    }

    public function void(User $user, Sale $sale): bool
    {
        return $user->hasRole(Role::Admin->value) || ($sale->cashier_id === $user->id && $this->viewAny($user));
    }

    public function return(User $user): bool
    {
        return $this->viewAny($user);
    }
}
