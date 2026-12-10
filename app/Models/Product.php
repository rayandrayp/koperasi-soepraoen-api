<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 */
#[Fillable(['sku', 'name', 'category_id', 'unit_id', 'purchase_price', 'selling_price', 'min_stock', 'is_active', 'is_online', 'is_favorite'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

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
