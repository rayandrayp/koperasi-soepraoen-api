<?php

namespace App\Models;

use App\Services\StockReservations;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $sku
 * @property string $name
 * @property int $category_id
 * @property int $unit_id
 * @property int $purchase_price
 * @property int $selling_price
 * @property int $min_stock
 * @property int $stock_on_hand
 * @property string|null $photo_path
 * @property bool $is_active
 * @property bool $is_online
 * @property bool $is_favorite
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Category $category
 * @property-read Unit $unit
 * @property-read Collection<int, ProductBarcode> $barcodes
 * @property-read int|string|null $reserved_quantity Diisi oleh scope withReservedQuantity.
 */
#[Fillable(['sku', 'name', 'category_id', 'unit_id', 'purchase_price', 'selling_price', 'min_stock', 'is_active', 'is_online', 'is_favorite'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * Menambah kolom `reserved_quantity`: jumlah reservasi pesanan online yang masih aktif.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithReservedQuantity(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select('products.*');
        }

        $query->selectSub(
            OrderItem::query()
                ->whereColumn('order_items.product_id', 'products.id')
                ->whereIn('order_items.order_id', Order::query()->reserving()->select('orders.id'))
                ->selectRaw('COALESCE(SUM(order_items.quantity), 0)'),
            'reserved_quantity',
        );
    }

    /**
     * Stok yang dapat dijual: stok fisik − reservasi aktif (tidak kurang dari 0).
     */
    public function stockAvailable(): int
    {
        $reserved = $this->reserved_quantity ?? (app(StockReservations::class)->reservedFor([$this->id])[$this->id] ?? 0);

        return max(0, $this->stock_on_hand - (int) $reserved);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purchase_price' => 'integer',
            'selling_price' => 'integer',
            'min_stock' => 'integer',
            'stock_on_hand' => 'integer',
            'is_active' => 'boolean',
            'is_online' => 'boolean',
            'is_favorite' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return HasMany<ProductBarcode, $this>
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }
}
