<?php

namespace App\Http\Requests\Report;

use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use Illuminate\Validation\Rule;

class TransactionReportRequest extends ReportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Default semua status. */
            'status' => ['sometimes', Rule::enum(SaleStatus::class)],
            /** `kasir` atau `online`. */
            'source' => ['sometimes', Rule::enum(SaleSource::class)],
            'cashier_id' => ['sometimes', 'integer'],
        ];
    }
}
