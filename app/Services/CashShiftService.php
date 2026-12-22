<?php

namespace App\Services;

use App\Enums\CashShiftStatus;
use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SaleReversalType;
use App\Enums\SaleStatus;
use App\Exceptions\BusinessException;
use App\Models\CashShift;
use App\Models\HeldCart;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReversal;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type ShiftSummary array{
 *     sales_count: int,
 *     sales_total: int,
 *     voided_count: int,
 *     voided_total: int,
 *     returns_count: int,
 *     returns_cash_refunded: int,
 *     order_refunds_cash: int,
 *     payments: array{cash: int, wallet: int, qris: int, credit: int},
 *     qris_unallocated: array{count: int, amount: int},
 *     cash_in: int,
 *     cash_out: int,
 *     expected_cash: int,
 * }
 */
class CashShiftService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function open(User $user, int $openingCash): CashShift
    {
        if ($this->currentFor($user) !== null) {
            throw $this->alreadyOpen();
        }

        try {
            return CashShift::create([
                'user_id' => $user->id,
                'status' => CashShiftStatus::Open,
                'opened_at' => now(),
                'opening_cash' => $openingCash,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Dua permintaan buka shift bersamaan: kolom unik open_user_id menolak yang kedua.
            throw $this->alreadyOpen();
        }
    }

    public function currentFor(User $user): ?CashShift
    {
        return CashShift::query()->open()->where('user_id', $user->id)->first();
    }

    /**
     * Mengunci shift terbuka milik pengguna. Semua penulisan yang memengaruhi kas shift
     * (penjualan, void, retur, tutup) mengunci baris shift lebih dulu.
     */
    public function lockOpenShift(User $user): CashShift
    {
        $shift = CashShift::query()->open()->where('user_id', $user->id)->lockForUpdate()->first();

        if ($shift === null) {
            throw new BusinessException(ErrorCode::ShiftNotOpen, 'Buka shift terlebih dahulu.', 409);
        }

        return $shift;
    }

    /**
     * Menutup shift: kas seharusnya dihitung server, selisih = kas fisik − kas seharusnya.
     * Keranjang tertahan di shift ini dihapus.
     */
    public function close(CashShift $shift, int $countedCash, ?string $note, User $actor): CashShift
    {
        return DB::transaction(function () use ($shift, $countedCash, $note, $actor) {
            /** @var CashShift $locked */
            $locked = CashShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new BusinessException(ErrorCode::ShiftClosed, 'Shift sudah ditutup.', 409);
            }

            $expected = $this->summarize($locked)['expected_cash'];

            $locked->update([
                'status' => CashShiftStatus::Closed,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'expected_cash' => $expected,
                'counted_cash' => $countedCash,
                'cash_difference' => $countedCash - $expected,
                'closing_note' => $note,
            ]);

            HeldCart::query()->where('cash_shift_id', $locked->id)->delete();

            $this->audit->record('shift.closed', $locked, null, [
                'cashier_id' => $locked->user_id,
                'expected_cash' => $expected,
                'counted_cash' => $countedCash,
                'cash_difference' => $countedCash - $expected,
                'closed_by_other' => $actor->id !== $locked->user_id,
            ]);

            return $locked;
        });
    }

    /**
     * Ringkasan shift. Kas seharusnya = kas awal + tunai masuk dari penjualan shift ini
     * − tunai keluar untuk void/retur yang diproses di shift ini (termasuk porsi QRIS
     * yang dikembalikan tunai) − pengembalian tunai pesanan QRIS yang dibatalkan di shift ini.
     *
     * @return ShiftSummary
     */
    public function summarize(CashShift $shift): array
    {
        $sales = Sale::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('status, COUNT(*) AS aggregate_count, COALESCE(SUM(total), 0) AS aggregate_total')
            ->groupBy('status')
            ->get()
            ->keyBy(fn (Sale $sale) => $sale->status->value);

        $count = fn (SaleStatus $status) => (int) $sales->get($status->value)?->getAttribute('aggregate_count');
        $total = fn (SaleStatus $status) => (int) $sales->get($status->value)?->getAttribute('aggregate_total');

        $payments = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.cash_shift_id', $shift->id)
            ->where('sales.status', '!=', SaleStatus::Voided->value)
            ->groupBy('sale_payments.method')
            ->selectRaw('sale_payments.method AS method, SUM(sale_payments.amount) AS aggregate_amount')
            ->pluck('aggregate_amount', 'method');

        $cashIn = (int) SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.cash_shift_id', $shift->id)
            ->where('sale_payments.method', PaymentMethod::Cash->value)
            ->sum('sale_payments.amount');

        $reversals = SaleReversal::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('type, COUNT(*) AS aggregate_count, COALESCE(SUM(cash_refunded + qris_refunded_cash), 0) AS aggregate_cash')
            ->groupBy('type')
            ->get()
            ->keyBy(fn (SaleReversal $reversal) => $reversal->type->value);

        $returns = $reversals->get(SaleReversalType::Return->value);
        $cashOut = (int) $reversals->sum(fn (SaleReversal $reversal) => (int) $reversal->getAttribute('aggregate_cash'));
        // Pesanan QRIS yang dibatalkan admin: uangnya dikembalikan tunai dari shift ini.
        $orderRefunds = (int) Order::query()->where('refund_cash_shift_id', $shift->id)->sum('qris_refunded_cash');
        $cashOut += $orderRefunds;

        // QRIS yang sudah dibayar pelanggan tetapi belum dipakai untuk penjualan: perlu ditindaklanjuti kasir.
        $unallocated = Payment::query()
            ->where('payable_type', $shift->getMorphClass())
            ->where('payable_id', $shift->id)
            ->where('status', PaymentStatus::Paid->value)
            ->whereNull('sale_id')
            ->selectRaw('COUNT(*) AS aggregate_count, COALESCE(SUM(amount), 0) AS aggregate_amount')
            ->first();

        return [
            'sales_count' => $count(SaleStatus::Completed) + $count(SaleStatus::Returned),
            'sales_total' => $total(SaleStatus::Completed) + $total(SaleStatus::Returned),
            'voided_count' => $count(SaleStatus::Voided),
            'voided_total' => $total(SaleStatus::Voided),
            'returns_count' => (int) $returns?->getAttribute('aggregate_count'),
            'returns_cash_refunded' => (int) $returns?->getAttribute('aggregate_cash'),
            'order_refunds_cash' => $orderRefunds,
            'payments' => [
                'cash' => (int) ($payments[PaymentMethod::Cash->value] ?? 0),
                'wallet' => (int) ($payments[PaymentMethod::Wallet->value] ?? 0),
                'qris' => (int) ($payments[PaymentMethod::Qris->value] ?? 0),
                'credit' => (int) ($payments[PaymentMethod::Credit->value] ?? 0),
            ],
            'qris_unallocated' => [
                'count' => (int) $unallocated?->getAttribute('aggregate_count'),
                'amount' => (int) $unallocated?->getAttribute('aggregate_amount'),
            ],
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'expected_cash' => $shift->opening_cash + $cashIn - $cashOut,
        ];
    }

    private function alreadyOpen(): BusinessException
    {
        return new BusinessException(ErrorCode::ShiftAlreadyOpen, 'Anda masih punya shift yang terbuka. Tutup dulu sebelum membuka shift baru.', 409);
    }
}
