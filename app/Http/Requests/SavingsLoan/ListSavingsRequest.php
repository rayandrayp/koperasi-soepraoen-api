<?php

namespace App\Http\Requests\SavingsLoan;

use App\Enums\MemberStatus;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama (sebagian), nomor anggota, atau unit kerja. */
            'q' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::enum(MemberStatus::class)],
            ...ListQuery::rules(['member_number', 'name']),
            ...ReportExport::rules(),
        ];
    }
}
