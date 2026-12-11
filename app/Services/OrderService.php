<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pesanan online: checkout dengan reservasi stok, perubahan status, serah terima (dicatat sebagai
 * penjualan sumber `online`), pembatalan, dan kedaluwarsa. Pesanan "bayar di toko" dibayar lewat
 * SaleService di kasir.
 *
 * @phpstan-type OrderLine array{product: Product, quantity: int, unit_price: int, total: int}
 */
class OrderService
{
    public function __construct(
        private readonly StockReservations $reservations,
        private readonly StockLedger $stock,
        private readonly WalletLedger $wallets,
        private readonly WalletPinService $pins,
        private readonly QrisPaymentService $qris,
        private readonly CashShiftService $shifts,
        private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Menghitung isi keranjang dengan harga dan stok tersedia saat ini, tanpa menyimpan apa pun.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return array{lines: list<OrderLine>, total: int}
     */
    public function preview(array $items): array
    {
        $products = $this->products($items, lock: false);
        $lines = $this->lines($products, $items);
        $this->reservations->assertAvailable($products, $this->quantities($items));

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'total'))];
    }

    /**
     * Membuat pesanan dan mereservasi stok. Saldo dipotong saat itu juga (PIN wajib); QRIS dibuat di gateway
     * setelah pesanan tersimpan. Pengulangan dengan Idempotency-Key dan isi sama mengembalikan pesanan lama.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return array{0: Order, 1: bool} pesanan dan apakah ini hasil pengulangan
     */
    public function checkout(Member $member, array $items, OrderPaymentMethod $method, ?string $pin, string $idempotencyKey, string $requestHash): array
    {
        $existing = $this->findReplay($member, $idempotencyKey, $requestHash);
        if ($existing !== null) {
            return [$existing, true];
        }

        PayTokenService::assertActive($member);

        if ($method === OrderPaymentMethod::Wallet) {
            $this->pins->verify($member->wallet, (string) $pin);
        }

        $sequence = $this->numbers->daily('ORD');

        [$order, $replayed] = StockReservations::transaction(function () use ($member, $items, $method, $idempotencyKey, $requestHash, $sequence) {
            // Urutan kunci: dompet → produk (sama dengan penjualan kasir).
            $wallet = $method === OrderPaymentMethod::Wallet
                ? Wallet::query()->where('member_id', $member->id)->lockForUpdate()->firstOrFail()
                : null;

            $products = $this->products($items, lock: true);

            $existing = $this->findReplay($member, $idempotencyKey, $requestHash);
            if ($existing !== null) {
                return [$existing, true];
            }

            $lines = $this->lines($products, $items);
            $this->reservations->assertAvailable($products, $this->quantities($items));
            $total = array_sum(array_column($lines, 'total'));

            if ($wallet !== null && $wallet->balance < $total) {
                throw new BusinessException(ErrorCode::WalletInsufficient, 'Saldo tidak cukup untuk pesanan ini. Pilih QRIS atau bayar di toko.', 409);
            }

            $minutes = match ($method) {
                OrderPaymentMethod::Wallet => null,
                OrderPaymentMethod::Qris => (int) config('koperasi.orders.qris_reservation_minutes'),
                OrderPaymentMethod::PayAtStore => (int) config('koperasi.orders.pay_at_store_reservation_minutes'),
            };

            $order = Order::create([
                'number' => 'ORD-'.substr($sequence, -6).sprintf('%03d', $this->numbers->next($sequence)),
                'member_id' => $member->id,
                'payment_method' => $method,
                'status' => OrderStatus::PendingPayment,
                'total' => $total,
                'pickup_code' => sprintf('%04d', random_int(0, 9999)),
                'reservation_expires_at' => $minutes === null ? null : now()->addMinutes($minutes),
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
            ]);

            foreach ($lines as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'sku' => $line['product']->sku,
                    'name' => $line['product']->name,
                    'unit_name' => $line['product']->unit->name,
                    'unit_price' => $line['unit_price'],
                    'unit_cost' => $line['product']->purchase_price,
                    'quantity' => $line['quantity'],
                    'total' => $line['total'],
                ]);
            }

            if ($wallet !== null) {
                $this->wallets->record($wallet, WalletTransactionType::Purchase, -$total, $order, "Pesanan {$order->number}");
                $order->transitionTo(OrderStatus::Paid, 'Dibayar dengan saldo.', $member->user_id, ['paid_at' => now()]);
            } else {
                $order->histories()->create(['status' => OrderStatus::PendingPayment, 'user_id' => $member->user_id]);
            }

            return [$order, false];
        });

        if (! $replayed && $method === OrderPaymentMethod::Qris) {
            $this->startQris($order, $member);
        }

        return [$order->refresh(), $replayed];
    }

    /**
     * Sinkronisasi QRIS pesanan saat anggota memantau status.
     */
    public function refresh(Order $order): Order
    {
        if ($order->payment_method === OrderPaymentMethod::Qris && $order->status === OrderStatus::PendingPayment && $order->payment !== null) {
            $this->qris->sync($order->payment);
            $order->refresh();
            $order->unsetRelation('payment');
        }

        return $order;
    }

    /**
     * Kasir/admin memajukan status pesanan yang sudah dibayar: `preparing` atau `ready_for_pickup`.
     */
    public function advance(Order $order, OrderStatus $target, User $actor): Order
    {
        return DB::transaction(function () use ($order, $target, $actor) {
            $locked = $this->lock($order);
            $allowed = [
                OrderStatus::Preparing->value => [OrderStatus::Paid],
                OrderStatus::ReadyForPickup->value => [OrderStatus::Paid, OrderStatus::Preparing],
            ][$target->value] ?? [];

            if (! in_array($locked->status, $allowed, true)) {
                throw $this->invalidTransition($locked, $target);
            }

            $locked->transitionTo($target, null, $actor->id);

            return $locked;
        });
    }

    /**
     * Serah terima pesanan yang sudah dibayar (saldo/QRIS) setelah kode ambil cocok. Reservasi diubah menjadi
     * `sale_out` dan dicatat sebagai penjualan sumber `online` tanpa shift (uangnya sudah diterima saat checkout).
     */
    public function complete(Order $order, string $pickupCode, User $actor): Order
    {
        $sequence = $this->numbers->daily('TRX');

        return DB::transaction(function () use ($order, $pickupCode, $actor, $sequence) {
            $locked = $this->lock($order);

            if ($locked->status === OrderStatus::PendingPayment) {
                throw new BusinessException(ErrorCode::OrderNotPayable, 'Pesanan belum dibayar. Pesanan bayar di toko diselesaikan lewat pembayaran di kasir.', 409);
            }

            if (! in_array($locked->status, [OrderStatus::Paid, OrderStatus::Preparing, OrderStatus::ReadyForPickup], true)) {
                throw $this->invalidTransition($locked, OrderStatus::Completed);
            }

            self::assertPickupCode($locked, $pickupCode);

            $payment = $locked->payment_method === OrderPaymentMethod::Qris
                ? Payment::query()->where('payable_type', $locked->getMorphClass())->where('payable_id', $locked->id)
                    ->where('status', PaymentStatus::Paid->value)->whereNull('sale_id')->lockForUpdate()->first()
                : null;

            // Kunci produk berurutan id sebelum menulis baris yang merujuk produk.
            $items = $locked->items()->reorder('product_id')->get();
            Product::query()->whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get();

            $sale = Sale::create([
                'number' => $this->numbers->nextDaily($sequence),
                'cash_shift_id' => null,
                'cashier_id' => $actor->id,
                'member_id' => $locked->member_id,
                'order_id' => $locked->id,
                'source' => SaleSource::Online,
                'status' => SaleStatus::Completed,
                'subtotal' => $locked->total,
                'discount_amount' => 0,
                'total' => $locked->total,
                'idempotency_key' => "order-{$locked->id}",
                'request_hash' => hash('sha256', "order-{$locked->id}"),
                'completed_at' => now(),
            ]);

            $this->recordSaleLines($sale, $items);

            $sale->payments()->create([
                'method' => $locked->payment_method === OrderPaymentMethod::Qris ? PaymentMethod::Qris : PaymentMethod::Wallet,
                'amount' => $locked->total,
                'payment_id' => $payment?->id,
            ]);
            $payment?->update(['sale_id' => $sale->id]);

            $locked->transitionTo(OrderStatus::Completed, "Diserahkan, struk {$sale->number}.", $actor->id, ['completed_at' => now()]);

            return $locked;
        });
    }

    /**
     * Membatalkan pesanan. Anggota hanya sebelum disiapkan dan bukan pesanan QRIS yang sudah dibayar;
     * admin kapan pun sebelum selesai dengan alasan. Saldo dikembalikan lewat refund; QRIS yang sudah
     * dibayar dikembalikan tunai dari shift terbuka milik admin.
     */
    public function cancel(Order $order, User $actor, ?string $reason): Order
    {
        $byStaff = $actor->hasRole(Role::Admin->value);

        // QRIS yang belum dibayar dibatalkan di gateway lebih dulu; bila ternyata sudah dibayar, pesanan menjadi `paid`.
        if ($order->status === OrderStatus::PendingPayment && $order->payment?->status === PaymentStatus::Pending) {
            try {
                $this->qris->cancel($order->payment);
            } catch (BusinessException $e) {
                if ($e->errorCode !== ErrorCode::QrisPaymentPaid) {
                    throw $e;
                }
            }
            $order->refresh();
        }

        return DB::transaction(function () use ($order, $actor, $reason, $byStaff) {
            $refundsQrisCash = $byStaff && $order->payment_method === OrderPaymentMethod::Qris && $order->status !== OrderStatus::PendingPayment;
            $shift = $refundsQrisCash ? $this->shifts->lockOpenShift($actor) : null;
            $locked = $this->lock($order);

            if ($locked->effectiveStatus() === OrderStatus::Expired) {
                return $this->markExpired($locked);
            }

            $cancellable = $byStaff
                ? ! $locked->status->isFinal()
                : $locked->status === OrderStatus::PendingPayment
                    || ($locked->status === OrderStatus::Paid && $locked->payment_method !== OrderPaymentMethod::Qris);

            if (! $cancellable) {
                $message = $locked->status->isFinal()
                    ? 'Pesanan sudah selesai atau dibatalkan.'
                    : 'Pesanan sudah disiapkan atau dibayar dengan QRIS; hubungi pengurus untuk membatalkan.';

                throw new BusinessException(ErrorCode::OrderNotCancellable, $message, 409);
            }

            $paid = $locked->status !== OrderStatus::PendingPayment;
            $walletRefunded = $paid && $locked->payment_method === OrderPaymentMethod::Wallet ? $locked->total : 0;
            $qrisRefunded = $paid && $locked->payment_method === OrderPaymentMethod::Qris ? $locked->total : 0;

            if ($qrisRefunded > 0 && $shift === null) {
                throw new BusinessException(ErrorCode::OrderNotCancellable, 'Pengembalian QRIS dilakukan tunai oleh admin dengan shift terbuka.', 409);
            }

            if ($walletRefunded > 0) {
                /** @var Wallet $wallet */
                $wallet = Wallet::query()->where('member_id', $locked->member_id)->lockForUpdate()->firstOrFail();
                $this->wallets->record($wallet, WalletTransactionType::Refund, $walletRefunded, $locked, "Pembatalan pesanan {$locked->number}");
            }

            $previous = $locked->status;
            $locked->transitionTo(OrderStatus::Cancelled, $reason, $actor->id, [
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'wallet_refunded' => $walletRefunded,
                'qris_refunded_cash' => $qrisRefunded,
                'refund_cash_shift_id' => $qrisRefunded > 0 ? $shift->id : null,
            ]);

            $this->audit->record('order.cancelled', $locked, ['status' => $previous->value], [
                'number' => $locked->number,
                'reason' => $reason,
                'by_member' => ! $byStaff,
                'wallet_refunded' => $walletRefunded,
                'qris_refunded_cash' => $qrisRefunded,
                'refund_cash_shift_id' => $locked->refund_cash_shift_id,
            ]);

            return $locked;
        });
    }

    /**
     * Menandai pesanan menunggu pembayaran yang lewat batas waktu sebagai `expired`. QRIS-nya disinkronkan
     * lebih dulu, sehingga pembayaran yang masuk tepat sebelum batas tetap diterima.
     */
    public function expireDue(): int
    {
        $count = 0;

        Order::query()
            ->where('status', OrderStatus::PendingPayment->value)
            ->where('reservation_expires_at', '<=', now())
            ->orderBy('id')
            ->each(function (Order $order) use (&$count) {
                if ($order->payment?->status === PaymentStatus::Pending) {
                    $this->qris->sync($order->payment, force: true);
                }

                $expired = DB::transaction(function () use ($order) {
                    $locked = $this->lock($order);

                    if ($locked->effectiveStatus() !== OrderStatus::Expired) {
                        return false;
                    }

                    $this->markExpired($locked);

                    return true;
                });

                $count += (int) $expired;
            });

        return $count;
    }

    private function startQris(Order $order, Member $member): void
    {
        try {
            $this->qris->createForOrder($order, $member->user);
        } catch (BusinessException $e) {
            // QRIS gagal dibuat: pesanan dibatalkan agar stok tidak tertahan, lalu error diteruskan.
            DB::transaction(function () use ($order) {
                $locked = $this->lock($order);
                if ($locked->status === OrderStatus::PendingPayment) {
                    $locked->transitionTo(OrderStatus::Cancelled, 'QRIS gagal dibuat.', null, ['cancelled_at' => now(), 'cancel_reason' => 'QRIS gagal dibuat.']);
                }
            });
            Log::warning('QRIS pesanan gagal dibuat.', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            throw $e;
        }
    }

    private function markExpired(Order $order): Order
    {
        $order->transitionTo(OrderStatus::Expired, 'Batas waktu pembayaran terlewati.');

        return $order;
    }

    /**
     * Snapshot item pesanan menjadi item penjualan dan mutasi `sale_out`.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    public function recordSaleLines(Sale $sale, Collection $items): void
    {
        foreach ($items as $item) {
            $sale->items()->create([
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit_name' => $item->unit_name,
                'unit_price' => $item->unit_price,
                'unit_cost' => $item->unit_cost,
                'quantity' => $item->quantity,
                'subtotal' => $item->total,
                'discount_amount' => 0,
                'total' => $item->total,
            ]);

            $this->stock->record($item->product, StockMovementType::SaleOut, -$item->quantity, $sale);
        }
    }

    public static function assertPickupCode(Order $order, string $pickupCode): void
    {
        if (! hash_equals($order->pickup_code, $pickupCode)) {
            throw new BusinessException(ErrorCode::PickupCodeInvalid, 'Kode ambil tidak cocok.', 422);
        }
    }

    private function lock(Order $order): Order
    {
        /** @var Order $locked */
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $order->setRawAttributes($locked->getAttributes(), true);

        return $locked;
    }

    private function invalidTransition(Order $order, OrderStatus $target): BusinessException
    {
        return new BusinessException(
            ErrorCode::OrderInvalidTransition,
            "Pesanan berstatus {$order->status->value} tidak dapat diubah menjadi {$target->value}.",
            409,
        );
    }

    private function findReplay(Member $member, string $idempotencyKey, string $requestHash): ?Order
    {
        $order = Order::query()->where('member_id', $member->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($order !== null && ! hash_equals($order->request_hash, $requestHash)) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk pesanan lain. Buat key baru untuk pesanan baru.', 422);
        }

        return $order;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return list<OrderLine>
     */
    private function lines(Collection $products, array $items): array
    {
        $lines = [];

        foreach ($items as $index => $item) {
            $product = $products->get($item['product_id']);

            if ($product === null || ! $product->is_active || ! $product->is_online) {
                throw new BusinessException(ErrorCode::ValidationFailed, 'Ada produk yang tidak dapat dipesan online.', 422, [
                    "items.{$index}.product_id" => ['Produk tidak tersedia untuk pesanan online.'],
                ]);
            }

            $lines[] = [
                'product' => $product,
                'quantity' => $item['quantity'],
                'unit_price' => $product->selling_price,
                'total' => $item['quantity'] * $product->selling_price,
            ];
        }

        if (array_sum(array_column($lines, 'total')) > SaleCalculator::MAX_SUBTOTAL) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Total pesanan melebihi batas.', 422, [
                'items' => ['Total satu pesanan maksimal Rp '.number_format(SaleCalculator::MAX_SUBTOTAL, 0, ',', '.').'.'],
            ]);
        }

        return $lines;
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return array<int, int>
     */
    private function quantities(array $items): array
    {
        return array_column($items, 'quantity', 'product_id');
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return Collection<int, Product>
     */
    private function products(array $items, bool $lock): Collection
    {
        $query = Product::query()->with('unit')->whereIn('id', array_column($items, 'product_id'))->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id')->toBase();
    }
}
