<?php

namespace App\Models;

use App\Enums\StockAdjustmentReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $product_id
 * @property int $quantity
 * @property StockAdjustmentReason $reason
 * @property string $note
 * @property int $created_by
 * @property Carbon $created_at
 */
class StockAdjustment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Penyesuaian stok tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Penyesuaian stok tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'reason' => StockAdjustmentReason::class,
        ];
    }
}
