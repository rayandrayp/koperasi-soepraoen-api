<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Baris penjualan berisi snapshot produk dan harga saat transaksi.
 *
 * @property int $id
 * @property int $sale_id
 * @property int $product_id
 * @property string $sku
 * @property string $name
 * @property string $unit_name
 * @property int $unit_price
 * @property int $unit_cost
 * @property int $quantity
 * @property int $subtotal
 * @property int $discount_amount
 * @property int $total
 * @property-read Product $product
 */
class SaleItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Item penjualan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Item penjualan tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'unit_cost' => 'integer',
            'quantity' => 'integer',
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'total' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
