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
            /** Bila true, frontend harus mengarahkan ke ganti password sebelum fitur lain. */
            'must_change_password' => $this->must_change_password,
            /** @var list<'admin'|'kasir'|'anggota'> */
            'roles' => $this->getRoleNames()->values()->all(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            /** Data keanggotaan; hanya untuk pengguna berperan anggota. */
            'member' => $this->whenLoaded('member', fn () => $this->member === null ? null : [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
                'work_unit' => $this->member->workUnit->name,
                'status' => $this->member->status,
                'phone' => $this->member->phone,
                /** Tanggal bergabung (Y-m-d). */
                'joined_at' => $this->member->joined_at->toDateString(),
            ]),
        ];
    }
}
