<?php

namespace App\Http\Requests\Product;

use App\Validation\ProductRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductBarcodeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 8–13 digit, unik di seluruh produk. */
            'barcode' => ProductRules::barcode(),
        ];
    }
}
