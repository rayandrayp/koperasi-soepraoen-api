<?php

namespace App\Http\Requests\Product;

use App\Models\Product;
use App\Validation\ProductRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Barcode dan foto diubah lewat endpoint masing-masing. Stok tidak diubah di sini.
 */
class UpdateProductRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('product');

        return ProductRules::fields($product);
    }
}
