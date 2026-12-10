<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Member;
use App\Models\User;

class MemberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::Admin->value);
    }

    public function view(User $user, Member $member): bool
    {
        return $user->hasRole(Role::Admin->value) || $member->user_id === $user->id;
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
