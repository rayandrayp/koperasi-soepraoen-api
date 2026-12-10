<?php

namespace App\Http\Requests\Stocktake;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CountStocktakeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            /** Hitungan fisik. `null` menghapus produk dari opname. */
            'items.*.counted_quantity' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * @return list<array{product_id: int, counted_quantity: int|null}>
     */
    public function counts(): array
    {
        /** @var list<array{product_id: int|string, counted_quantity: int|string|null}> $items */
        $items = $this->validated('items');

        return array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'counted_quantity' => $item['counted_quantity'] === null ? null : (int) $item['counted_quantity'],
        ], $items);
    }
}
