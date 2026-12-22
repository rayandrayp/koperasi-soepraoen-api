<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Enums\SaleReversalType;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\CashShift;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReversal;
use App\Models\StoreCredit;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Void dan retur seluruh transaksi: stok dikembalikan (`sale_return_in`), tunai dan porsi QRIS
 * dicatat keluar tunai dari kas shift pemroses, dan saldo dikembalikan lewat refund. Void hanya
 * selama shift penjualan masih terbuka (uang keluar dari laci yang sama); retur memakai shift
 * terbuka milik pemroses dan dibatasi sekian hari. Kredit belanja penjualan itu dibatalkan (tanpa uang keluar).
 */
class SaleReversalService
{
    public function __construct(
        private readonly CashShiftService $shifts,
        private readonly SupervisorAuthorizer $supervisor,
        private readonly StockLedger $ledger,
        private readonly WalletLedger $wallets,
        private readonly AuditLogger $audit,
        private readonly StoreCreditService $credits,
    ) {}

    /**
     * @param  array{username: string, password: string}|null  $supervisor
     * @return array{0: SaleReversal, 1: bool} pembalikan dan apakah ini hasil pengulangan
     */
    public function reverse(
        Sale $sale,
        SaleReversalType $type,
        User $requester,
        string $reason,
        ?array $supervisor,
        string $idempotencyKey,
    ): array {
        $existing = $this->findReplay($sale, $type, $requester, $idempotencyKey);

        if ($existing !== null) {
            return [$existing, true];
        }

        $authorizer = $this->supervisor->authorize($requester, $supervisor, $type === SaleReversalType::Void ? 'void' : 'retur');

        return DB::transaction(function () use ($sale, $type, $requester, $reason, $authorizer, $idempotencyKey) {
            $shift = $type === SaleReversalType::Void
                ? $this->lockSaleShiftForVoid($sale)
                : $this->shifts->lockOpenShift($requester);

            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            $existing = $this->findReplay($locked, $type, $requester, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            if ($type === SaleReversalType::Return) {
                $days = (int) config('koperasi.pos.return_days');

                if ($locked->completed_at->lt(now()->subDays($days))) {
                    throw new BusinessException(ErrorCode::ReturnPeriodExpired, "Retur hanya bisa dalam {$days} hari sejak transaksi.", 422);
                }
            }

            $cashRefunded = (int) $locked->payments()->where('method', PaymentMethod::Cash->value)->sum('amount');
            $walletRefunded = (int) $locked->payments()->where('method', PaymentMethod::Wallet->value)->sum('amount');
            // QRIS dikembalikan tunai dari kas shift pemroses (refund lewat gateway di luar cakupan).
            $qrisRefundedCash = (int) $locked->payments()->where('method', PaymentMethod::Qris->value)->sum('amount');
            /** @var StoreCredit|null $credit */
            $credit = StoreCredit::query()->where('sale_id', $locked->id)->lockForUpdate()->first();
            if ($credit !== null) {
                $this->credits->assertCancellable($credit);
            }

            $reversal = SaleReversal::create([
                'sale_id' => $locked->id,
                'type' => $type,
                'reason' => $reason,
                'cash_shift_id' => $shift->id,
                'cash_refunded' => $cashRefunded,
                'wallet_refunded' => $walletRefunded,
                'credit_cancelled' => $credit->amount ?? 0,
                'qris_refunded_cash' => $qrisRefundedCash,
                'requested_by' => $requester->id,
                'authorized_by' => $authorizer->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            // Saldo dikembalikan lewat refund (juga bila anggota kini nonaktif: saldo tidak boleh hilang).
            if ($walletRefunded > 0 && $locked->member_id !== null) {
                /** @var Wallet $wallet */
                $wallet = Wallet::query()->where('member_id', $locked->member_id)->firstOrFail();
                $label = $type === SaleReversalType::Void ? 'void' : 'retur';
                $this->wallets->record($wallet, WalletTransactionType::Refund, $walletRefunded, $reversal, "Pengembalian {$locked->number} ({$label})");
            }

            if ($credit !== null) {
                $this->credits->cancelForReversal($credit, $reversal);
            }

            // Urutan id produk sama dengan penjualan agar penguncian tidak saling menunggu.
            $items = $locked->items()->reorder('product_id')->with('product')->get();

            foreach ($items as $item) {
                /** @var SaleItem $item */
                $this->ledger->record($item->product, StockMovementType::SaleReturnIn, $item->quantity, $reversal, "{$locked->number}: {$reason}");
            }

            $locked->update([
                'status' => $type === SaleReversalType::Void ? SaleStatus::Voided : SaleStatus::Returned,
            ]);

            $this->audit->record($type === SaleReversalType::Void ? 'sale.voided' : 'sale.returned', $locked, [
                'status' => SaleStatus::Completed->value,
            ], [
                'status' => $locked->status->value,
                'number' => $locked->number,
                'total' => $locked->total,
                'cash_refunded' => $cashRefunded,
                'cash_shift_id' => $shift->id,
                'wallet_refunded' => $walletRefunded,
                'credit_cancelled' => $credit->amount ?? 0,
                'credit_number' => $credit?->number,
                'qris_refunded_cash' => $qrisRefundedCash,
                'reason' => $reason,
                'authorized_by' => $authorizer->id,
            ]);

            return [$reversal, false];
        });
    }

    private function lockSaleShiftForVoid(Sale $sale): CashShift
    {
        if ($sale->cash_shift_id === null) {
            throw new BusinessException(ErrorCode::VoidNotAllowed, 'Penjualan pesanan online yang dibayar sebelum diserahkan tidak punya shift. Gunakan retur.', 409);
        }

        /** @var CashShift $shift */
        $shift = CashShift::query()->whereKey($sale->cash_shift_id)->lockForUpdate()->firstOrFail();

        if (! $shift->isOpen()) {
            throw new BusinessException(ErrorCode::VoidNotAllowed, 'Shift penjualan ini sudah ditutup. Gunakan retur.', 409);
        }

        return $shift;
    }

    /**
     * Pengulangan permintaan yang sama (key, pemroses, dan jenis sama) mengembalikan hasil lama;
     * selain itu penjualan yang sudah dibalik ditolak.
     */
    private function findReplay(Sale $sale, SaleReversalType $type, User $requester, string $idempotencyKey): ?SaleReversal
    {
        $reversal = SaleReversal::query()->where('sale_id', $sale->id)->first();

        if ($reversal === null) {
            return null;
        }

        if ($reversal->type === $type && $reversal->requested_by === $requester->id && $reversal->idempotency_key === $idempotencyKey) {
            return $reversal;
        }

        $label = $reversal->type === SaleReversalType::Void ? 'di-void' : 'diretur';

        throw new BusinessException(ErrorCode::SaleAlreadyReversed, "Penjualan {$sale->number} sudah {$label}.", 409);
    }
}
