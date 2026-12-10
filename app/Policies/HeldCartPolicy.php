<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\HeldCart;
use App\Models\User;

/**
 * Keranjang tertahan hanya milik kasir yang menahannya.
 */
class HeldCartPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, HeldCart $cart): bool
    {
        return $cart->user_id === $user->id && $this->viewAny($user);
    }

    public function delete(User $user, HeldCart $cart): bool
    {
        return $this->update($user, $cart);
    }
}
