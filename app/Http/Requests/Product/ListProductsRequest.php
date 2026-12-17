<?php

namespace App\Http\Requests\Product;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListProductsRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama (sebagian), awalan SKU, atau barcode tepat. */
            'q' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
            'is_online' => ['sometimes', 'boolean'],
            'is_favorite' => ['sometimes', 'boolean'],
            /** `true` = hanya produk dengan stok minimum > 0 dan stok ≤ stok minimum. */
            'low_stock' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['name', 'sku', 'selling_price', 'stock_on_hand', 'created_at']),
        ];
    }
}
