<?php

namespace App\Http\Requests\Purchase;

use App\Http\Support\LocalDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
            /** Nomor faktur supplier; unik per supplier. */
            'invoice_number' => ['nullable', 'string', 'max:50', Rule::unique('purchases', 'invoice_number')->where('supplier_id', $this->integer('supplier_id'))],
            /** Tanggal barang diterima (zona waktu toko); tidak boleh di masa depan. */
            'purchased_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('is_active', true)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            /** Harga beli per satuan dalam rupiah. Total dihitung server. */
            'items.*.unit_cost' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ];
    }

    /**
     * @return list<array{product_id: int, quantity: int, unit_cost: int}>
     */
    public function items(): array
    {
        /** @var list<array{product_id: int|string, quantity: int|string, unit_cost: int|string}> $items */
        $items = $this->validated('items');

        return array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'unit_cost' => (int) $item['unit_cost'],
        ], $items);
    }
}
