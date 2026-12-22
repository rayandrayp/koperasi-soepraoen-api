<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\ErrorCode;
use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PayTokenStatus;
use App\Enums\PosBillStatus;
use App\Enums\PosBillType;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\CashShift;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PosBill;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletPayToken;
use Illuminate\Support\Collection;

/**
 * @phpstan-type SaleItemInput array{product_id: int, quantity: int}
 * @phpstan-type PaymentInput array{method: PaymentMethod, amount: int, cash_received: int|null, pay_token_id: int|null, pos_bill_id: int|null, qris_payment_id: int|null}
 * @phpstan-type WalletPayment array{member: Member, wallet: Wallet, amount: int, token: WalletPayToken|null, bill: PosBill|null}
 * @phpstan-type CreditPayment array{member: Member, bill: PosBill, amount: int, tenor: int}
 */
class SaleService
{
    /** Awalan nomor kredit belanja, mis. `KRD-2612-0001`. */
    public const CREDIT_PREFIX = 'KRD';

    public function __construct(
        private readonly SaleCalculator $calculator,
        private readonly CashShiftService $shifts,
        private readonly SupervisorAuthorizer $supervisor,
        private readonly StockLedger $ledger,
        private readonly WalletLedger $wallets,
        private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
        private readonly StockReservations $reservations,
        private readonly OrderService $orders,
        private readonly StoreCreditService $credits,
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
        $creditSequence = in_array(PaymentMethod::Credit, array_column($payments, 'method'), true) ? $this->numbers->monthly(self::CREDIT_PREFIX) : null;

        return StockReservations::transaction(function () use ($cashier, $items, $discountType, $discountValue, $payments, $authorizer, $idempotencyKey, $requestHash, $sequence, $creditSequence) {
            // Kunci shift lebih dulu: menyerialkan transaksi satu kasir dan mencegah penjualan masuk ke shift yang sedang ditutup.
            $shift = $this->shifts->lockOpenShift($cashier);

            $existing = $this->findReplay($cashier, $idempotencyKey, $requestHash);
            if ($existing !== null) {
                return [$existing, true];
            }

            // Urutan kunci: shift → kode bayar/QR tagihan → dompet → QR tagihan kredit → anggota → pembayaran QRIS → produk.
            $walletPayment = $this->lockWalletPayment($payments, $cashier, $shift);
            $creditPayment = $this->lockCreditPayment($payments, $cashier, $shift);
            if ($walletPayment !== null && $creditPayment !== null && $walletPayment['member']->id !== $creditPayment['member']->id) {
                throw new BusinessException(ErrorCode::PayCodeNotOwner, 'Pembayaran saldo dan kredit harus milik anggota yang sama.', 422);
            }
            $qrisPayment = $this->lockQrisPayment($payments, $cashier, $shift);

            // Kunci produk berurutan id sebelum insert yang ber-foreign key ke produk (mencegah deadlock).
            $products = $this->products($items, lock: true);
            $calculation = $this->calculator->calculate($products, $items, $discountType, $discountValue);
            // Barang yang dicadangkan untuk pesanan online tidak boleh terjual di kasir.
            $this->reservations->assertAvailable($products, array_column($items, 'quantity', 'product_id'));

            if ($calculation->requiresAuthorization() && $authorizer === null) {
                throw new BusinessException(ErrorCode::SupervisorAuthFailed, 'Harga berubah dan diskon kini melebihi batas; butuh otorisasi admin.', 403);
            }

            $this->assertPayments($payments, $calculation->total);

            $sale = Sale::create([
                'number' => $this->numbers->nextDaily($sequence),
                'cash_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'member_id' => $walletPayment['member']->id ?? $creditPayment['member']->id ?? null,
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

            $this->recordPayments($sale, $payments, $qrisPayment);

            if ($walletPayment !== null) {
                $this->chargeWallet($walletPayment, $sale);
            }

            if ($creditPayment !== null && $creditSequence !== null) {
                $this->credits->create($sale, $creditPayment['member'], $creditPayment['amount'], $creditPayment['tenor'], $this->numbers->nextDaily($creditSequence));
                $creditPayment['bill']->update(['status' => PosBillStatus::Completed, 'sale_id' => $sale->id, 'completed_at' => now()]);
            }

            $qrisPayment?->update(['sale_id' => $sale->id]);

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

    /**
     * Pembayaran pesanan online "bayar di toko" di kasir. Item dan harga diambil dari pesanan (tidak dapat
     * diubah, tanpa diskon); kode ambil harus cocok, dan pembayaran saldo harus milik anggota pemesan.
     * Pesanan langsung `paid` lalu `completed`; penjualan bersumber `online` di shift kasir ini.
     *
     * @param  list<PaymentInput>  $payments
     * @return array{0: Sale, 1: bool} penjualan dan apakah ini hasil pengulangan
     */
    public function createForOrder(
        User $cashier,
        Order $order,
        string $pickupCode,
        array $payments,
        string $idempotencyKey,
        string $requestHash,
    ): array {
        $existing = $this->findReplay($cashier, $idempotencyKey, $requestHash);
        if ($existing !== null) {
            return [$existing, true];
        }

        $creditIndex = array_search(PaymentMethod::Credit, array_column($payments, 'method'), true);
        if ($creditIndex !== false) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Pesanan online tidak dapat dibayar dengan kredit belanja.', 422, [
                "payments.{$creditIndex}.method" => ['Kredit hanya untuk belanja langsung di kasir.'],
            ]);
        }

        $sequence = $this->numbers->daily('TRX');

        return StockReservations::transaction(function () use ($cashier, $order, $pickupCode, $payments, $idempotencyKey, $requestHash, $sequence) {
            // Urutan kunci: shift → pesanan → kode bayar/QR tagihan → dompet → pembayaran QRIS → produk.
            $shift = $this->shifts->lockOpenShift($cashier);

            $existing = $this->findReplay($cashier, $idempotencyKey, $requestHash);
            if ($existing !== null) {
                return [$existing, true];
            }

            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_method !== OrderPaymentMethod::PayAtStore) {
                throw new BusinessException(ErrorCode::OrderNotPayable, 'Pesanan ini dibayar online; serahkan lewat penyelesaian pesanan.', 409);
            }

            match ($locked->effectiveStatus()) {
                OrderStatus::PendingPayment => null,
                OrderStatus::Expired => throw new BusinessException(ErrorCode::OrderExpired, 'Batas waktu pesanan sudah lewat. Minta anggota memesan ulang.', 409),
                default => throw new BusinessException(ErrorCode::OrderNotPayable, 'Pesanan sudah dibayar atau dibatalkan.', 409),
            };

            OrderService::assertPickupCode($locked, $pickupCode);

            $walletPayment = $this->lockWalletPayment($payments, $cashier, $shift);
            if ($walletPayment !== null && $walletPayment['member']->id !== $locked->member_id) {
                throw new BusinessException(ErrorCode::PayCodeNotOwner, 'Kode bayar atau QR tagihan bukan milik anggota pemesan.', 422);
            }
            $qrisPayment = $this->lockQrisPayment($payments, $cashier, $shift);

            $items = $locked->items()->reorder('product_id')->get();
            $products = $this->products(array_values(array_map(fn (OrderItem $item) => ['product_id' => $item->product_id, 'quantity' => $item->quantity], $items->all())), lock: true);
            $this->reservations->assertAvailable($products, $items->pluck('quantity', 'product_id')->all(), $locked->id);

            $this->assertPayments($payments, $locked->total);

            $sale = Sale::create([
                'number' => $this->numbers->nextDaily($sequence),
                'cash_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'member_id' => $locked->member_id,
                'order_id' => $locked->id,
                'source' => SaleSource::Online,
                'status' => SaleStatus::Completed,
                'subtotal' => $locked->total,
                'discount_amount' => 0,
                'total' => $locked->total,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'completed_at' => now(),
            ]);

            $this->orders->recordSaleLines($sale, $items);
            $this->recordPayments($sale, $payments, $qrisPayment);

            if ($walletPayment !== null) {
                $this->chargeWallet($walletPayment, $sale);
            }

            $qrisPayment?->update(['sale_id' => $sale->id]);

            $locked->transitionTo(OrderStatus::Paid, 'Dibayar di kasir.', $cashier->id, ['paid_at' => now(), 'reservation_expires_at' => null]);
            $locked->transitionTo(OrderStatus::Completed, "Diserahkan, struk {$sale->number}.", $cashier->id, ['completed_at' => now()]);

            return [$sale, false];
        }, attempts: 3);
    }

    /**
     * @param  list<PaymentInput>  $payments
     */
    private function recordPayments(Sale $sale, array $payments, ?Payment $qrisPayment): void
    {
        foreach ($payments as $payment) {
            $sale->payments()->create([
                'method' => $payment['method'],
                'amount' => $payment['amount'],
                'cash_received' => $payment['cash_received'],
                'change_amount' => $payment['method'] === PaymentMethod::Cash ? (int) $payment['cash_received'] - $payment['amount'] : null,
                'wallet_pay_token_id' => $payment['method'] === PaymentMethod::Wallet ? $payment['pay_token_id'] : null,
                'pos_bill_id' => in_array($payment['method'], [PaymentMethod::Wallet, PaymentMethod::Credit], true) ? $payment['pos_bill_id'] : null,
                'payment_id' => $payment['method'] === PaymentMethod::Qris ? $qrisPayment?->id : null,
            ]);
        }
    }

    /**
     * Memvalidasi dan mengunci kode bayar / QR tagihan serta dompet anggota untuk pembayaran saldo.
     * Jumlah saldo harus sama dengan nominal yang ditebus/disetujui; saldo diperiksa ulang saat dipotong.
     *
     * @param  list<PaymentInput>  $payments
     * @return WalletPayment|null
     */
    private function lockWalletPayment(array $payments, User $cashier, CashShift $shift): ?array
    {
        $index = array_search(PaymentMethod::Wallet, array_column($payments, 'method'), true);

        if ($index === false) {
            return null;
        }

        $payment = $payments[$index];
        $token = null;
        $bill = null;

        if (($payment['pay_token_id'] === null) === ($payment['pos_bill_id'] === null)) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Pembayaran saldo butuh tepat satu kode bayar atau QR tagihan.', 422, [
                "payments.{$index}.pay_token_id" => ['Isi salah satu: pay_token_id atau pos_bill_id.'],
            ]);
        }

        if ($payment['pay_token_id'] !== null) {
            $token = WalletPayToken::query()->whereKey($payment['pay_token_id'])->lockForUpdate()->first();

            if ($token === null || $token->claimed_by !== $cashier->id || $token->cash_shift_id !== $shift->id) {
                throw new BusinessException(ErrorCode::PayCodeInvalid, 'Kode bayar belum ditebus oleh kasir ini.', 422);
            }

            match ($token->effectiveStatus()) {
                PayTokenStatus::Claimed => null,
                PayTokenStatus::Used => throw new BusinessException(ErrorCode::PayCodeUsed, 'Kode bayar sudah dipakai.', 409),
                default => throw new BusinessException(ErrorCode::PayCodeExpired, 'Tebusan kode bayar sudah tidak berlaku. Minta anggota membuat kode baru.', 422),
            };

            $member = $token->member;
            $amount = (int) $token->claimed_amount;
        } else {
            $bill = PosBill::query()->whereKey($payment['pos_bill_id'])->lockForUpdate()->first();

            if ($bill === null || $bill->type !== PosBillType::Wallet || $bill->cashier_id !== $cashier->id || $bill->cash_shift_id !== $shift->id) {
                throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan saldo tidak ditemukan untuk kasir ini.', 422);
            }

            match ($bill->effectiveStatus()) {
                PosBillStatus::Authorized => null,
                PosBillStatus::Expired => throw new BusinessException(ErrorCode::PosBillExpired, 'Tagihan sudah kedaluwarsa.', 422),
                default => throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan belum disetujui anggota atau sudah ditutup.', 409),
            };

            /** @var Member $member */
            $member = $bill->member;
            $amount = (int) $bill->wallet_amount;
        }

        PayTokenService::assertActive($member);

        if ($payment['amount'] !== $amount) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Jumlah saldo tidak sama dengan nominal yang disetujui.', 422, [
                "payments.{$index}.amount" => ['Jumlah saldo harus Rp '.$this->rupiah($amount).'.'],
            ]);
        }

        /** @var Wallet $wallet */
        $wallet = Wallet::query()->where('member_id', $member->id)->lockForUpdate()->firstOrFail();

        if ($wallet->balance < $amount) {
            throw new BusinessException(ErrorCode::WalletInsufficient, 'Saldo anggota berubah dan kini tidak cukup. Tebus ulang kode atau buat QR tagihan baru.', 409);
        }

        return ['member' => $member, 'wallet' => $wallet, 'amount' => $amount, 'token' => $token, 'bill' => $bill];
    }

    /**
     * Memvalidasi dan mengunci QR tagihan kredit yang sudah disetujui anggota, lalu mengunci baris anggota dan
     * memeriksa ulang limit dan tunggakan (kredit lain bisa terjadi di antara persetujuan dan finalisasi).
     *
     * @param  list<PaymentInput>  $payments
     * @return CreditPayment|null
     */
    private function lockCreditPayment(array $payments, User $cashier, CashShift $shift): ?array
    {
        $index = array_search(PaymentMethod::Credit, array_column($payments, 'method'), true);

        if ($index === false) {
            return null;
        }

        $payment = $payments[$index];
        $bill = $payment['pos_bill_id'] === null ? null : PosBill::query()->whereKey($payment['pos_bill_id'])->lockForUpdate()->first();

        if ($bill === null || $bill->type !== PosBillType::Credit || $bill->cashier_id !== $cashier->id || $bill->cash_shift_id !== $shift->id) {
            throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan kredit tidak ditemukan untuk kasir ini.', 422);
        }

        match ($bill->effectiveStatus()) {
            PosBillStatus::Authorized => null,
            PosBillStatus::Expired => throw new BusinessException(ErrorCode::PosBillExpired, 'Tagihan kredit sudah kedaluwarsa.', 422),
            default => throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan kredit belum disetujui anggota atau sudah ditutup.', 409),
        };

        $amount = (int) $bill->credit_amount;
        if ($payment['amount'] !== $amount) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Jumlah kredit tidak sama dengan nominal yang disetujui.', 422, [
                "payments.{$index}.amount" => ['Jumlah kredit harus Rp '.$this->rupiah($amount).'.'],
            ]);
        }

        /** @var Member $member */
        $member = Member::query()->with('rank')->whereKey($bill->member_id)->lockForUpdate()->firstOrFail();
        $this->credits->assertCanUse($member, $amount);

        return ['member' => $member, 'bill' => $bill, 'amount' => $amount, 'tenor' => (int) $bill->credit_tenor];
    }

    /**
     * Mengunci pembayaran QRIS yang sudah lunas milik kasir dan shift ini. Satu pembayaran QRIS
     * hanya untuk satu penjualan, dengan nominal yang sama persis.
     *
     * @param  list<PaymentInput>  $payments
     */
    private function lockQrisPayment(array $payments, User $cashier, CashShift $shift): ?Payment
    {
        $index = array_search(PaymentMethod::Qris, array_column($payments, 'method'), true);

        if ($index === false) {
            return null;
        }

        $input = $payments[$index];
        $payment = Payment::query()->whereKey($input['qris_payment_id'])->lockForUpdate()->first();

        if ($payment === null || $payment->user_id !== $cashier->id
            || $payment->payable_type !== $shift->getMorphClass() || $payment->payable_id !== $shift->id) {
            throw new BusinessException(ErrorCode::QrisPaymentInvalid, 'Pembayaran QRIS tidak ditemukan untuk kasir dan shift ini.', 422);
        }

        if ($payment->sale_id !== null) {
            throw new BusinessException(ErrorCode::QrisPaymentUsed, 'Pembayaran QRIS ini sudah dipakai untuk penjualan lain.', 409);
        }

        match ($payment->status) {
            PaymentStatus::Paid => null,
            PaymentStatus::Pending => throw new BusinessException(ErrorCode::QrisPaymentNotPaid, 'QRIS belum dibayar pelanggan.', 409),
            default => throw new BusinessException(ErrorCode::QrisPaymentInvalid, 'QRIS sudah tidak berlaku. Buat QRIS baru.', 422),
        };

        if ($input['amount'] !== $payment->amount) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Jumlah QRIS tidak sama dengan nominal yang dibayar pelanggan.', 422, [
                "payments.{$index}.amount" => ['Jumlah QRIS harus Rp '.$this->rupiah($payment->amount).'.'],
            ]);
        }

        return $payment;
    }

    /**
     * @param  WalletPayment  $payment
     */
    private function chargeWallet(array $payment, Sale $sale): void
    {
        $this->wallets->record($payment['wallet'], WalletTransactionType::Purchase, -$payment['amount'], $sale, "Belanja {$sale->number}");

        $payment['token']?->update(['status' => PayTokenStatus::Used, 'sale_id' => $sale->id, 'used_at' => now()]);
        $payment['bill']?->update(['status' => PosBillStatus::Completed, 'sale_id' => $sale->id, 'completed_at' => now()]);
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
