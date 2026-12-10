<?php

namespace App\Http\Requests\HeldCart;

use App\Http\Requests\Concerns\ReadsCart;
use App\Validation\SaleRules;
use Illuminate\Foundation\Http\FormRequest;

class HeldCartRequest extends FormRequest
{
    use ReadsCart;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Penanda untuk kasir, mis. nama pembeli. */
            'label' => ['nullable', 'string', 'max:50'],
            ...SaleRules::cart($this->string('discount.type')->value()),
        ];
    }

    /**
     * @return array{label: string|null, items: list<array{product_id: int, quantity: int}>, discount_type: string|null, discount_value: int|null}
     */
    public function cart(): array
    {
        $label = $this->validated('label');

        return [
            'label' => is_string($label) ? $label : null,
            'items' => $this->cartItems(),
            'discount_type' => $this->discountType()?->value,
            'discount_value' => $this->discountValue(),
        ];
    }
}
