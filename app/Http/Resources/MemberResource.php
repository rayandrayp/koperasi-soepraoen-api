<?php

namespace App\Http\Resources;

use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Member
 */
class MemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member_number' => $this->member_number,
            'name' => $this->name,
            'work_unit' => new MasterDataResource($this->workUnit),
            'phone' => $this->phone,
            'status' => $this->status,
            'joined_at' => $this->joined_at->toDateString(),
            'salary_deduction_amount' => $this->salary_deduction_amount,
            /** Saldo belanja saat ini (rupiah). */
            'balance' => $this->wallet->balance,
            'account' => [
                /** Akun hasil impor belum punya password sampai admin melakukan reset password. */
                'has_password' => $this->user->password !== null,
                'must_change_password' => $this->user->must_change_password,
                'last_login_at' => $this->user->last_login_at?->toIso8601String(),
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
