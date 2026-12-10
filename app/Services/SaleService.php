<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type SaleItemInput array{product_id: int, quantity: int}
 * @phpstan-type PaymentInput array{method: PaymentMethod, amount: int, cash_received: int|null}
 */
class SaleService
{
    public function __construct(
        private readonly SaleCalculator $calculator,
        private readonly CashShiftService $shifts,
        private readonly SupervisorAuthorizer $supervisor,
        private readonly StockLedger $ledger,
        private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Perhitungan tanpa menyimpan apa pun, untuk ditampilkan kasir sebelum bayar.
     *
     * @param  list<SaleItemInput>  $items
     */
    public function preview(array $items, ?DiscountType $discountType, ?int $discountValue): SaleCalculation
    {
        return $this->calculator->calculate($this->products($items, lock: false), $items, $discountType, $discountValue);
    }

    /**
     * Membuat penjualan secara atomik: penjualan, item (snapshot), pengurangan stok, dan pembayaran.
     * Permintaan ulang dengan Idempotency-Key dan isi yang sama mengembalikan penjualan yang sudah ada.
     *
     * @param  list<SaleItemInput>  $items
     * @param  list<PaymentInput>  $payments
     * @param  array{username: string, password: string}|null  $supervisor
     * @return array{0: Sale, 1: bool} penjualan dan apakah ini hasil pengulangan
     */
    public function create(
        User $cashier,
        array $items,
        ?DiscountType $discountType,
        ?int $discountValue,
        array $payments,
        ?array $supervisor,
        string $idempotencyKey,
        string $requestHash,
    ): array {
        $existing = $this->findReplay($cashier, $idempotencyKey, $requestHash);

        if ($existing !== null) {
            return [$existing, true];
        }

        // Otorisasi diperiksa sebelum transaksi agar verifikasi password tidak menahan kunci.
        $authorizer = $this->preview($items, $discountType, $discountValue)->requiresAuthorization()
            ? $this->supervisor->authorize($cashier, $supervisor, 'diskon di atas batas')
            : null;

        $sequence = $this->numbers->daily('TRX');

        return DB::transaction(function () use ($cashier, $items, $discountType, $discountValue, $payments, $authorizer, $idempotencyKey, $requestHash, $sequence) {
            // Kunci shift lebih dulu: menyerialkan transaksi satu kasir dan mencegah penjualan masuk ke shift yang sedang ditutup.
            $shift = $this->shifts->lockOpenShift($cashier);

            $existing = $this->findReplay($cashier, $idempotencyKey, $requestHash);
            if ($existing !== null) {
                return [$existing, true];
            }

            // Kunci produk berurutan id sebelum insert yang ber-foreign key ke produk (mencegah deadlock).
            $calculation = $this->calculator->calculate($this->products($items, lock: true), $items, $discountType, $discountValue);

            if ($calculation->requiresAuthorization() && $authorizer === null) {
                throw new BusinessException(ErrorCode::SupervisorAuthFailed, 'Harga berubah dan diskon kini melebihi batas; butuh otorisasi admin.', 403);
            }

            $this->assertPayments($payments, $calculation->total);

            $sale = Sale::create([
                'number' => $this->numbers->nextDaily($sequence),
                'cash_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'source' => SaleSource::Kasir,
                'status' => SaleStatus::Completed,
                'subtotal' => $calculation->subtotal,
                'discount_type' => $calculation->discountType,
                'discount_value' => $calculation->discountValue,
                'discount_amount' => $calculation->discountAmount,
                'total' => $calculation->total,
                'discount_authorized_by' => $calculation->requiresAuthorization() ? $authorizer?->id : null,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'completed_at' => now(),
            ]);

            foreach ($calculation->lines as $line) {
                $product = $line['product'];

                $sale->items()->create([
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'unit_name' => $product->unit->name,
                    'unit_price' => $line['unit_price'],
                    'unit_cost' => $product->purchase_price,
                    'quantity' => $line['quantity'],
                    'subtotal' => $line['subtotal'],
                    'discount_amount' => $line['discount_amount'],
                    'total' => $line['total'],
                ]);

                $this->ledger->record($product, StockMovementType::SaleOut, -$line['quantity'], $sale);
            }

            foreach ($payments as $payment) {
                $sale->payments()->create([
                    'method' => $payment['method'],
                    'amount' => $payment['amount'],
                    'cash_received' => $payment['cash_received'],
                    'change_amount' => $payment['method'] === PaymentMethod::Cash ? (int) $payment['cash_received'] - $payment['amount'] : null,
                ]);
            }

            if ($sale->discount_authorized_by !== null) {
                $this->audit->record('sale.discount_authorized', $sale, null, [
                    'number' => $sale->number,
                    'subtotal' => $sale->subtotal,
                    'discount_amount' => $sale->discount_amount,
                    'max_without_authorization' => $calculation->maxDiscountWithoutAuthorization,
                    'authorized_by' => $sale->discount_authorized_by,
                ]);
            }

            return [$sale, false];
        }, attempts: 3);
    }

    private function findReplay(User $cashier, string $idempotencyKey, string $requestHash): ?Sale
    {
        $sale = Sale::query()->where('cashier_id', $cashier->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($sale !== null && ! hash_equals($sale->request_hash, $requestHash)) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk transaksi lain. Buat key baru untuk transaksi baru.', 422);
        }

        return $sale;
    }

    /**
     * @param  list<PaymentInput>  $payments
     */
    private function assertPayments(array $payments, int $total): void
    {
        $paid = array_sum(array_column($payments, 'amount'));

        if ($paid !== $total) {
            throw new BusinessException(
                ErrorCode::PaymentTotalMismatch,
                sprintf('Jumlah pembayaran (Rp %s) tidak sama dengan total belanja (Rp %s). Hitung ulang lewat pratinjau.', $this->rupiah($paid), $this->rupiah($total)),
                422,
            );
        }

        foreach ($payments as $index => $payment) {
            if ($payment['method'] === PaymentMethod::Cash && (int) $payment['cash_received'] < $payment['amount']) {
                throw new BusinessException(ErrorCode::ValidationFailed, 'Uang diterima kurang dari jumlah tunai.', 422, [
                    "payments.{$index}.cash_received" => ['Uang diterima tidak boleh kurang dari jumlah tunai.'],
                ]);
            }
        }
    }

    /**
     * @param  list<SaleItemInput>  $items
     * @return Collection<int, Product>
     */
    private function products(array $items, bool $lock): Collection
    {
        $query = Product::query()
            ->with('unit')
            ->whereIn('id', array_column($items, 'product_id'))
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id')->toBase();
    }

    private function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
