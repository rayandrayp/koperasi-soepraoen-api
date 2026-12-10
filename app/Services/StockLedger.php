<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Satu-satunya jalur pengubah stok: menulis baris stock_movements dan
 * memperbarui cache products.stock_on_hand dalam transaksi yang sama.
 */
class StockLedger
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function record(
        Product $product,
        StockMovementType $type,
        int $quantity,
        ?Model $reference = null,
        ?string $reason = null,
    ): StockMovement {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Mutasi stok harus di dalam transaksi database.');
        }

        if ($quantity === 0) {
            throw new LogicException('Jumlah mutasi stok tidak boleh nol.');
        }

        /** @var Product $locked */
        $locked = Product::query()->whereKey($product->getKey())->lockForUpdate()->firstOrFail();
        $stockAfter = $locked->stock_on_hand + $quantity;

        if ($stockAfter < 0) {
            throw new BusinessException(ErrorCode::StockInsufficient, "Stok {$locked->name} tidak cukup.", 409);
        }

        $locked->forceFill(['stock_on_hand' => $stockAfter])->save();
        $product->setRawAttributes($locked->getAttributes(), true);

        $actorId = $this->auth->guard()->id();

        return StockMovement::create([
            'product_id' => $locked->id,
            'type' => $type,
            'quantity' => $quantity,
            'stock_after' => $stockAfter,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'reason' => $reason,
            'user_id' => is_int($actorId) ? $actorId : null,
        ]);
    }
}
