<?php

namespace App\Services;

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StockAdjustmentService
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    public function adjust(Product $product, int $quantity, StockAdjustmentReason $reason, string $note, User $user): StockMovement
    {
        return DB::transaction(function () use ($product, $quantity, $reason, $note, $user) {
            // Kunci produk sebelum insert: foreign key mengambil shared lock pada produk, dan
            // menaikkannya ke exclusive lock di StockLedger memicu deadlock antarproses.
            Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            $adjustment = StockAdjustment::create([
                'product_id' => $product->id,
                'quantity' => $quantity,
                'reason' => $reason,
                'note' => $note,
                'created_by' => $user->id,
            ]);

            $movement = $this->ledger->record(
                $product,
                StockMovementType::Adjustment,
                $quantity,
                $adjustment,
                "{$reason->label()}: {$note}",
            );

            $this->audit->record(
                'stock.adjusted',
                $product,
                ['stock_on_hand' => $movement->stock_after - $quantity],
                [
                    'stock_on_hand' => $movement->stock_after,
                    'quantity' => $quantity,
                    'reason' => $reason->value,
                    'note' => $note,
                ],
            );

            return $movement;
        });
    }
}
