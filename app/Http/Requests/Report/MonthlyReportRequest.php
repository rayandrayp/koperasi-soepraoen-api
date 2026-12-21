<?php

namespace App\Http\Requests\Report;

use App\Http\Support\Export\ReportExport;
use Illuminate\Foundation\Http\FormRequest;

class MonthlyReportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Bulan laporan (`YYYY-MM`, zona toko). */
            'period' => ['required', 'date_format:Y-m'],
            ...ReportExport::rules(),
        ];
    }
}
