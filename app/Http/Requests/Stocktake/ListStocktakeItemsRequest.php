<?php

namespace App\Http\Requests\Stocktake;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListStocktakeItemsRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `true` = hanya produk yang selisih, `false` = hanya yang cocok. */
            'has_difference' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['counted_at', 'difference']),
        ];
    }
}
