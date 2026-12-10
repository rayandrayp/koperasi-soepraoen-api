<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\CashShift;
use App\Models\User;

/**
 * Kasir hanya melihat dan menutup shift miliknya; admin semua shift.
 */
class CashShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value]);
    }

    public function view(User $user, CashShift $shift): bool
    {
        return $user->hasRole(Role::Admin->value) || ($shift->user_id === $user->id && $this->viewAny($user));
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function close(User $user, CashShift $shift): bool
    {
        return $this->view($user, $shift);
    }
}
