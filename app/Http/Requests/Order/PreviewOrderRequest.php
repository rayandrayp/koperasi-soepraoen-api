<?php

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewOrderRequest extends FormRequest
{
    public const MAX_QUANTITY = 999;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Isi keranjang. Harga dan total dihitung server dari harga saat ini. */
            'items' => ['required', 'array', 'min:1', 'max:'.(int) config('koperasi.orders.max_lines')],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
        ];
    }

    /**
     * @return list<array{product_id: int, quantity: int}>
     */
    public function cartItems(): array
    {
        /** @var list<array{product_id: int|string, quantity: int|string}> $items */
        $items = $this->validated('items');

        return array_map(fn (array $item) => ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']], $items);
    }
}
