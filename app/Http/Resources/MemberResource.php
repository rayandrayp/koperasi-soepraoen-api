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
            /** NRP/NIP/No Anggota USIPA; juga username login anggota. */
            'member_number' => $this->member_number,
            /** ID Pelanggan USIPA; null sampai diisi. */
            'usipa_customer_id' => $this->usipa_customer_id,
            'name' => $this->name,
            'rank' => $this->rank === null ? null : new RankResource($this->rank),
            'work_unit' => new MasterDataResource($this->workUnit),
            'satker' => $this->satker === null ? null : new MasterDataResource($this->satker),
            'phone' => $this->phone,
            /** Status akun: boleh login dan memakai saldo atau tidak. */
            'status' => $this->status,
            /** Status keanggotaan USIPA. */
            'membership_status' => $this->membership_status,
            'joined_at' => $this->joined_at->toDateString(),
            'salary_deduction_amount' => $this->salary_deduction_amount,
            /** Batas kredit belanja khusus anggota (rupiah); null = ikut pangkat/bawaan. Limit efektif: `GET /members/{id}/store-credit`. */
            'credit_limit' => $this->credit_limit,
            /** Saldo belanja saat ini (rupiah). */
            'balance' => $this->wallet->balance,
            'account' => [
                /** Tahap akun login; `temporary` = memegang password sementara yang belum diganti. */
                'status' => $this->user->accountStatus(),
                /** Akun hasil impor belum punya password sampai admin menerbitkannya. */
                'has_password' => $this->user->password !== null,
                'must_change_password' => $this->user->must_change_password,
                /** Batas pakai password sementara; null bila tidak ada batas atau password sudah diganti. */
                'temporary_password_expires_at' => $this->user->temporary_password_expires_at?->toIso8601String(),
                'last_login_at' => $this->user->last_login_at?->toIso8601String(),
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
