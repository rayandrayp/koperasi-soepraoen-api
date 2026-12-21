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
            /** Cari nomor atau nama anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            'work_unit_id' => ['sometimes', 'integer'],
        ];
    }
}
