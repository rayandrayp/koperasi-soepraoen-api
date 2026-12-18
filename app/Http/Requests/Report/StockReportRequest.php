<?php

namespace App\Http\Requests\Report;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class StockReportRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama atau SKU. */
            'q' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer'],
            /** Default hanya produk aktif. */
            'is_active' => ['sometimes', 'boolean'],
            /** Hanya produk dengan stok fisik ≤ stok minimum. */
            'low_stock' => ['sometimes', 'boolean'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['name', 'sku', 'stock_on_hand', 'stock_value']),
        ];
    }
}
