<?php

namespace App\Http\Requests\Report;

use App\Enums\MemberStatus;
use Illuminate\Validation\Rule;

class WalletReportRequest extends ReportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Cari nomor atau nama anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::enum(MemberStatus::class)],
            'work_unit_id' => ['sometimes', 'integer'],
        ];
    }
}
