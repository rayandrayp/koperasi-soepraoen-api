<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{lines: list<array{product: Product, quantity: int, unit_price: int, total: int}>, total: int} $resource
 */
class OrderPreviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var list<array{product_id: int, name: string, unit_name: string, unit_price: int, quantity: int, total: int}> */
            'items' => array_map(fn (array $line) => [
                'product_id' => $line['product']->id,
                'name' => $line['product']->name,
                'unit_name' => $line['product']->unit->name,
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'total' => $line['total'],
            ], $this->resource['lines']),
            /** @var int */
            'total' => $this->resource['total'],
        ];
    }
}
