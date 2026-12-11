<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Produk di katalog anggota: tanpa harga beli dan stok fisik.
 *
 * @mixin Product
 */
class CatalogProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $available = $this->stockAvailable();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->whenLoaded('category', fn () => ['id' => $this->category->id, 'name' => $this->category->name]),
            /** Satuan jual, mis. `pcs`. */
            'unit' => $this->whenLoaded('unit', fn () => $this->unit->name),
            /** Harga saat ini (rupiah). Harga final dihitung ulang saat checkout. */
            'price' => $this->selling_price,
            /** Stok yang masih bisa dipesan = stok fisik − yang sudah dipesan online. */
            'stock_available' => $available,
            'in_stock' => $available > 0,
            'photo_url' => $this->photo_path === null ? null : Storage::disk('public')->url($this->photo_path),
        ];
    }
}
