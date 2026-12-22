<?php

namespace App\Http\Requests\Report;

class MemberPurchaseReportRequest extends ReportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Cari NRP (tepat) atau nama anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            'work_unit_id' => ['sometimes', 'integer'],
            'rank_id' => ['sometimes', 'integer'],
            'satker_id' => ['sometimes', 'integer'],
        ];
    }
}
