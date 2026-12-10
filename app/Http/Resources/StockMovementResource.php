<?php

namespace App\Http\Resources;

use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Stocktake;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu baris kartu stok.
 *
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reference = $this->reference;

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'type' => $this->type,
            /** Positif = masuk, negatif = keluar. */
            'quantity' => $this->quantity,
            'stock_after' => $this->stock_after,
            /** Dokumen sumber; `type`: import_batch, purchase, stock_adjustment, stocktake. */
            'reference' => $this->reference_type === null ? null : [
                'type' => $this->reference_type,
                'id' => $this->reference_id,
                'number' => $reference instanceof Purchase || $reference instanceof Stocktake ? $reference->number : null,
            ],
            'reason' => $this->reason,
            'user' => new ActorResource($this->whenLoaded('user')),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
