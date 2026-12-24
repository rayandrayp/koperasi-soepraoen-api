<?php

namespace App\Http\Requests\Member;

use App\Enums\MemberAccountStatus;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMembersRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama (sebagian) atau awal NRP/nomor anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::enum(MemberStatus::class)],
            /** Tahap akun login: belum punya password, memegang password sementara, atau sudah mengganti password. */
            'account_status' => ['sometimes', Rule::enum(MemberAccountStatus::class)],
            'membership_status' => ['sometimes', Rule::enum(MembershipStatus::class)],
            'work_unit_id' => ['sometimes', 'integer'],
            'rank_id' => ['sometimes', 'integer'],
            'satker_id' => ['sometimes', 'integer'],
            ...ListQuery::rules(['member_number', 'name', 'joined_at', 'created_at']),
        ];
    }
}
