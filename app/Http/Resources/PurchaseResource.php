<?php

namespace App\Http\Resources;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Purchase
 */
class PurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nomor pembelian, mis. `PB-20261210-0001`. */
            'number' => $this->number,
            'supplier' => [
                'id' => $this->supplier->id,
                'name' => $this->supplier->name,
            ],
            'invoice_number' => $this->invoice_number,
            /** Tanggal barang diterima (Y-m-d). */
            'purchased_on' => $this->purchased_on->toDateString(),
            /** Total dalam rupiah, dihitung server dari item. */
            'total_amount' => $this->total_amount,
            'notes' => $this->notes,
            'is_voided' => $this->voided_at !== null,
            /** @var list<array{product: ProductSummaryResource, quantity: int, unit_cost: int, subtotal: int}> */
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (PurchaseItem $item) => [
                'product' => new ProductSummaryResource($item->product),
                'quantity' => $item->quantity,
                'unit_cost' => $item->unit_cost,
                'subtotal' => $item->subtotal,
            ])->all()),
            'created_by' => new ActorResource($this->whenLoaded('creator')),
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by' => new ActorResource($this->whenLoaded('voider')),
            'void_reason' => $this->void_reason,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
