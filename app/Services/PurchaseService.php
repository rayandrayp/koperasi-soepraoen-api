<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly NumberSequence $numbers,
        private readonly ProductService $products,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Mencatat barang masuk. Total dihitung di server; harga beli produk diperbarui ke harga terakhir.
     *
     * @param  array<string, mixed>  $data  supplier_id, invoice_number, purchased_on, notes
     * @param  list<array{product_id: int, quantity: int, unit_cost: int}>  $items
     */
    public function create(array $data, array $items, User $user): Purchase
    {
        $sequence = $this->numbers->daily('PB');

        return DB::transaction(function () use ($data, $items, $user, $sequence) {
            // Kunci produk berurutan id agar dua pembelian bersamaan tidak saling menunggu (deadlock).
            $products = Product::query()
                ->whereIn('id', array_column($items, 'product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $purchase = Purchase::create([
                ...$data,
                'number' => $this->numbers->nextDaily($sequence),
                'total_amount' => array_sum(array_map(fn (array $item) => $item['quantity'] * $item['unit_cost'], $items)),
                'created_by' => $user->id,
            ]);

            foreach ($items as $item) {
                /** @var Product $product */
                $product = $products[$item['product_id']];

                $purchase->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'subtotal' => $item['quantity'] * $item['unit_cost'],
                ]);

                $this->ledger->record($product, StockMovementType::PurchaseIn, $item['quantity'], $purchase);

                if ($product->purchase_price !== $item['unit_cost']) {
                    $this->products->update($product, ['purchase_price' => $item['unit_cost']]);
                }
            }

            return $purchase;
        }, attempts: 3);
    }

    /**
     * Membatalkan pembelian dengan mutasi pembalik. Ditolak bila stok sudah terpakai
     * sehingga akan negatif. Harga beli produk tidak dikembalikan.
     */
    public function void(Purchase $purchase, string $reason, User $user): Purchase
    {
        return DB::transaction(function () use ($purchase, $reason, $user) {
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw new BusinessException(ErrorCode::PurchaseAlreadyVoided, "Pembelian {$locked->number} sudah dibatalkan.", 409);
            }

            $items = $locked->items()->reorder('product_id')->with('product')->get();

            foreach ($items as $item) {
                /** @var PurchaseItem $item */
                $this->ledger->record($item->product, StockMovementType::PurchaseVoid, -$item->quantity, $locked, $reason);
            }

            $locked->update([
                'voided_at' => now(),
                'voided_by' => $user->id,
                'void_reason' => $reason,
            ]);

            $this->audit->record('purchase.voided', $locked, null, [
                'number' => $locked->number,
                'total_amount' => $locked->total_amount,
                'reason' => $reason,
            ]);

            return $locked;
        });
    }
}
