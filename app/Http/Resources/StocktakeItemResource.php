<?php

namespace App\Http\Resources;

use App\Models\StocktakeItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StocktakeItem
 */
class StocktakeItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'product' => new ProductSummaryResource($this->product),
            /** Stok sistem saat hitungan diisi. */
            'system_quantity' => $this->system_quantity,
            'counted_quantity' => $this->counted_quantity,
            /** Hitungan − stok sistem; diterapkan sebagai mutasi `stocktake` saat konfirmasi. */
            'difference' => $this->difference,
            /** HPP (harga beli) saat hitungan diisi. */
            'unit_cost' => $this->unit_cost,
            /** HPJ (harga jual) saat hitungan diisi. */
            'unit_price' => $this->unit_price,
            'counted_at' => $this->counted_at->toIso8601String(),
        ];
    }
}
