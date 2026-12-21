<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $stocktake_id
 * @property int $product_id
 * @property int $system_quantity
 * @property int $counted_quantity
 * @property int $difference
 * @property int $unit_cost HPP (harga beli) saat hitungan diisi
 * @property int $unit_price HPJ (harga jual) saat hitungan diisi
 * @property int $counted_by
 * @property Carbon $counted_at
 * @property-read Product $product
 */
class StocktakeItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'system_quantity' => 'integer',
            'counted_quantity' => 'integer',
            'difference' => 'integer',
            'unit_cost' => 'integer',
            'unit_price' => 'integer',
            'counted_at' => 'datetime',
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
