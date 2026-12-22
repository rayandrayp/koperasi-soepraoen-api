<?php

namespace App\Http\Requests\Report;

use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Laporan kredit belanja: posisi saat laporan dibuat, tanpa rentang tanggal.
 */
class StoreCreditReportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari NRP (tepat) atau nama anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            ...ReportExport::rules(),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
