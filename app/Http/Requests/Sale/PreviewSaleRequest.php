<?php

namespace App\Http\Requests\Sale;

use App\Http\Requests\Concerns\ReadsCart;
use App\Validation\SaleRules;
use Illuminate\Foundation\Http\FormRequest;

class PreviewSaleRequest extends FormRequest
{
    use ReadsCart;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return SaleRules::cart($this->string('discount.type')->value());
    }
}
