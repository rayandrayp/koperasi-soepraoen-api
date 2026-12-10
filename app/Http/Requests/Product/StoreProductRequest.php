<?php

namespace App\Http\Requests\Product;

use App\Validation\ProductRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...ProductRules::fields(),
            'barcodes' => ['sometimes', 'array', 'max:10'],
            'barcodes.*' => ['distinct', ...ProductRules::barcode()],
        ];
    }
}
