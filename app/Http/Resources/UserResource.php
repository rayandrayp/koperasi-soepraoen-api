<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            /** @var list<'admin'|'kasir'|'anggota'> */
            'roles' => $this->getRoleNames()->values()->all(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
