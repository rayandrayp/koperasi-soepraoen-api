<?php

namespace App\Http\Requests\Sale;

use App\Http\Requests\Concerns\ReadsCart;
use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use App\Validation\SaleRules;
use Illuminate\Foundation\Http\FormRequest;

class ReverseSaleRequest extends FormRequest
{
    use ReadsCart, RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            ...SaleRules::supervisor(),
        ];
    }
}
