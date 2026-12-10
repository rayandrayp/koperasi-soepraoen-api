<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ProductBarcode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'category' => new MasterDataResource($this->category),
            'unit' => new UnitResource($this->unit),
            /** @var list<string> */
            'barcodes' => $this->barcodes->map(fn (ProductBarcode $barcode) => $barcode->barcode)->values()->all(),
            /** Harga beli dalam rupiah. */
            'purchase_price' => $this->purchase_price,
            /** Harga jual (kasir = online) dalam rupiah. */
            'selling_price' => $this->selling_price,
            'min_stock' => $this->min_stock,
            /** Stok fisik (jumlah mutasi stok). */
            'stock_on_hand' => $this->stock_on_hand,
            'photo_url' => $this->photo_path === null ? null : Storage::disk('public')->url($this->photo_path),
            'is_active' => $this->is_active,
            'is_online' => $this->is_online,
            'is_favorite' => $this->is_favorite,
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
