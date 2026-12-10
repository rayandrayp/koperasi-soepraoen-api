<?php

namespace App\Http\Requests\Purchase;

use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListPurchasesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nomor pembelian atau nomor faktur (awalan). */
            'q' => ['sometimes', 'string', 'max:50'],
            'supplier_id' => ['sometimes', 'integer'],
            /** Tanggal pembelian mulai (Y-m-d). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal pembelian sampai (Y-m-d). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['sometimes', 'in:active,voided'],
            ...ListQuery::rules(['purchased_on', 'created_at', 'total_amount', 'number']),
        ];
    }
}
