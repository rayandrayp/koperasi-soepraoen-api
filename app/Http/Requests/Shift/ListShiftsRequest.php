<?php

namespace App\Http\Requests\Shift;

use App\Enums\CashShiftStatus;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListShiftsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Filter kasir (hanya untuk admin; kasir selalu melihat shift miliknya). */
            'user_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', Rule::enum(CashShiftStatus::class)],
            /** Tanggal buka mulai (Y-m-d, zona waktu toko). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal buka sampai (Y-m-d, zona waktu toko). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['opened_at']),
        ];
    }
}
