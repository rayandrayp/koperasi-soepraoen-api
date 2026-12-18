<?php

namespace App\Http\Requests\SalaryTopup;

use App\Enums\SalaryTopupStatus;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSalaryTopupsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode `YYYY-MM`. */
            'period' => ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'status' => ['sometimes', Rule::enum(SalaryTopupStatus::class)],
            ...ReportExport::rules(),
            ...ListQuery::rules(['created_at', 'period']),
        ];
    }
}
