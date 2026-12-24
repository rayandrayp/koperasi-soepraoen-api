<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Reservasi stok pesanan online. Reservasi bukan mutasi stok: stok fisik (`stock_on_hand`) tetap,
 * dan stok tersedia = stok fisik − jumlah item pesanan yang reservasinya masih aktif.
 * Pemeriksaan ketersediaan harus dilakukan setelah baris produk dikunci, di dalam {@see self::transaction()}
 * agar tidak terjadi oversell.
 */
class StockReservations
{
    /**
     * Transaksi READ COMMITTED untuk operasi yang memeriksa reservasi. Setiap penambahan reservasi terjadi
     * sambil memegang kunci produk, sehingga setelah produk dikunci pembacaan reservasi harus melihat data
     * terbaru yang sudah di-commit, bukan snapshot REPEATABLE READ yang diambil sebelum kunci didapat.
     * Dipakai juga oleh {@see PayTokenService::issue()}, yang butuh isolasi dan percobaan ulang yang sama.
     * Di dalam transaksi yang sudah berjalan (mis. test), level isolasi tidak dapat diubah dan dibiarkan.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function transaction(Closure $callback, int $attempts = 3): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            if (DB::transactionLevel() === 0 && DB::getDriverName() === 'mysql') {
                DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            try {
                return DB::transaction($callback);
            } catch (PDOException $e) {
                $concurrency = $e instanceof DeadlockException
                    || str_contains($e->getMessage(), 'Deadlock found')
                    || str_contains($e->getMessage(), 'Lock wait timeout');

                if ($attempt >= $attempts || ! $concurrency || DB::transactionLevel() > 0) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Jumlah reservasi aktif per produk.
     *
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public function reservedFor(array $productIds, ?int $exceptOrderId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        return OrderItem::query()
            ->whereIn('order_items.product_id', $productIds)
            ->whereIn('order_items.order_id', Order::query()->reserving()->select('orders.id'))
            ->when($exceptOrderId !== null, fn ($q) => $q->where('order_items.order_id', '!=', $exceptOrderId))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id AS product_id, SUM(order_items.quantity) AS reserved')
            ->pluck('reserved', 'product_id')
            ->map(fn ($value) => (int) $value)
            ->all();
    }

    /**
     * Menolak bila jumlah yang diminta melebihi stok tersedia. Produk harus sudah dikunci.
     *
     * @param  Collection<int, Product>  $products  dikunci, kolom id
     * @param  array<int, int>  $quantities  product_id => jumlah
     */
    public function assertAvailable(Collection $products, array $quantities, ?int $exceptOrderId = null): void
    {
        $reserved = $this->reservedFor(array_keys($quantities), $exceptOrderId);

        foreach ($quantities as $productId => $quantity) {
            $product = $products->get($productId);
            $available = (int) $product?->stock_on_hand - ($reserved[$productId] ?? 0);

            if ($product !== null && $quantity > $available) {
                $message = $available > 0
                    ? "Stok {$product->name} tersedia tinggal {$available}."
                    : "Stok {$product->name} habis atau sedang dipesan online.";

                throw new BusinessException(ErrorCode::StockInsufficient, $message, 409);
            }
        }
    }
}
