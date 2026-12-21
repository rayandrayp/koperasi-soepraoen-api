<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\StockMovementType;
use App\Enums\StocktakeStatus;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stok opname. Saat hitungan diisi, stok sistem saat itu disimpan; saat konfirmasi
 * yang diterapkan adalah selisihnya, sehingga penjualan setelah barang dihitung tidak terhapus.
 */
class StocktakeService
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
    ) {}

    public function create(?string $notes, User $user): Stocktake
    {
        $sequence = $this->numbers->daily('OPN');

        return DB::transaction(fn () => Stocktake::create([
            'number' => $this->numbers->nextDaily($sequence),
            'status' => StocktakeStatus::Draft,
            'notes' => $notes,
            'created_by' => $user->id,
        ]), attempts: 3);
    }

    /**
     * Mengisi atau mengganti hitungan fisik. `counted_quantity: null` menghapus produk dari opname.
     *
     * @param  list<array{product_id: int, counted_quantity: int|null}>  $counts
     */
    public function count(Stocktake $stocktake, array $counts, User $user): Stocktake
    {
        return DB::transaction(function () use ($stocktake, $counts, $user) {
            $locked = $this->lockDraft($stocktake);
            $products = Product::query()->whereIn('id', array_column($counts, 'product_id'))->get(['id', 'stock_on_hand', 'purchase_price', 'selling_price'])->keyBy('id');

            foreach ($counts as $count) {
                if ($count['counted_quantity'] === null) {
                    $locked->items()->where('product_id', $count['product_id'])->delete();

                    continue;
                }

                /** @var Product $product */
                $product = $products[$count['product_id']];
                $system = $product->stock_on_hand;

                $locked->items()->updateOrCreate(['product_id' => $count['product_id']], [
                    'system_quantity' => $system,
                    'counted_quantity' => $count['counted_quantity'],
                    'difference' => $count['counted_quantity'] - $system,
                    'unit_cost' => $product->purchase_price,
                    'unit_price' => $product->selling_price,
                    'counted_by' => $user->id,
                    'counted_at' => now(),
                ]);
            }

            $locked->touch();

            return $locked;
        });
    }

    public function confirm(Stocktake $stocktake, User $user): Stocktake
    {
        return DB::transaction(function () use ($stocktake, $user) {
            $locked = $this->lockDraft($stocktake);
            $items = $locked->items()->orderBy('product_id')->with('product')->get();

            if ($items->isEmpty()) {
                throw new BusinessException(ErrorCode::StocktakeEmpty, 'Opname belum berisi hitungan produk.');
            }

            $adjusted = $items->filter(fn (StocktakeItem $item) => $item->difference !== 0);

            foreach ($adjusted as $item) {
                $this->ledger->record($item->product, StockMovementType::Stocktake, $item->difference, $locked, "Opname {$locked->number}");
            }

            $locked->update([
                'status' => StocktakeStatus::Confirmed,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
            ]);

            $this->audit->record('stocktake.confirmed', $locked, null, [
                'number' => $locked->number,
                'counted_products' => $items->count(),
                'adjusted_products' => $adjusted->count(),
                'quantity_added' => $adjusted->sum(fn (StocktakeItem $item) => max($item->difference, 0)),
                'quantity_removed' => $adjusted->sum(fn (StocktakeItem $item) => max(-$item->difference, 0)),
            ]);

            return $locked;
        });
    }

    public function cancel(Stocktake $stocktake): Stocktake
    {
        return DB::transaction(function () use ($stocktake) {
            $locked = $this->lockDraft($stocktake);
            $locked->update(['status' => StocktakeStatus::Cancelled, 'cancelled_at' => now()]);

            return $locked;
        });
    }

    private function lockDraft(Stocktake $stocktake): Stocktake
    {
        /** @var Stocktake $locked */
        $locked = Stocktake::query()->whereKey($stocktake->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== StocktakeStatus::Draft) {
            $state = $locked->status === StocktakeStatus::Confirmed ? 'sudah dikonfirmasi' : 'sudah dibatalkan';

            throw new BusinessException(ErrorCode::StocktakeClosed, "Opname {$locked->number} {$state}.", 409);
        }

        return $locked;
    }
}
