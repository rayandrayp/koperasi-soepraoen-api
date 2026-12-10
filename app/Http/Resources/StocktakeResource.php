<?php

namespace App\Http\Resources;

use App\Models\Stocktake;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Stocktake
 */
class StocktakeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nomor opname, mis. `OPN-20261210-0001`. */
            'number' => $this->number,
            'status' => $this->status,
            'notes' => $this->notes,
            /** Jumlah produk yang sudah dihitung. */
            'counted_products' => $this->whenCounted('items'),
            /** Jumlah produk yang hitungannya berbeda dari stok sistem. */
            'products_with_difference' => $this->whenCounted('items_with_difference'),
            'created_by' => new ActorResource($this->whenLoaded('creator')),
            'confirmed_by' => new ActorResource($this->whenLoaded('confirmer')),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
