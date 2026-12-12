<?php

namespace App\Http\Resources;

use App\Models\HeldCart;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * @mixin HeldCart
 */
class HeldCartResource extends JsonResource
{
    /**
     * @param  Collection<int, Product>|null  $products  produk keranjang, kunci id (dimuat sekali oleh controller)
     */
    public function __construct(HeldCart $resource, private readonly ?Collection $products = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            /**
             * Harga ditampilkan dari data produk saat ini; hitung total lewat `POST /sales/preview`.
             * `product` null bila produk sudah dihapus.
             *
             * @var list<array{product_id: int, quantity: int, product: array{sku: string, name: string, selling_price: int, stock_on_hand: int, is_active: bool}|null}>
             */
            'items' => array_map(function (array $item) {
                $product = $this->products?->get($item['product_id']);

                return [
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'product' => $product === null ? null : [
                        'sku' => $product->sku,
                        'name' => $product->name,
                        'selling_price' => $product->selling_price,
                        'stock_on_hand' => $product->stock_on_hand,
                        'is_active' => $product->is_active,
                    ],
                ];
            }, $this->items),
            'discount' => $this->discount_type === null ? null : [
                'type' => $this->discount_type,
                'value' => $this->discount_value,
            ],
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
