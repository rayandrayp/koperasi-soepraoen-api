<?php

namespace App\Http\Requests\Catalog;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListCatalogRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama produk. */
            'q' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer'],
            /** Hanya produk yang stoknya tersedia. */
            'in_stock' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['name', 'selling_price']),
        ];
    }
}
