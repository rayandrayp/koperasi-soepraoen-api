<?php

namespace App\Http\Resources;

use App\Enums\PosBillStatus;
use App\Enums\PosBillType;
use App\Enums\WalletTransactionType;
use App\Models\PosBill;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\StoreCreditService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * QR tagihan dari sisi anggota yang memindainya.
 *
 * @phpstan-import-type CreditSummary from StoreCreditService
 * @phpstan-import-type CreditQuote from StoreCreditService
 *
 * @mixin PosBill
 */
class PosBillScanResource extends JsonResource
{
    /**
     * @param  array{summary: CreditSummary, options: list<CreditQuote>}|null  $credit  limit anggota dan pilihan tenor (tagihan `credit`)
     */
    public function __construct(PosBill $resource, private readonly ?Wallet $wallet = null, private readonly ?array $credit = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->effectiveStatus();
        $isCredit = $this->type === PosBillType::Credit;
        $walletAmount = $isCredit ? 0 : $this->wallet_amount ?? min($this->wallet->balance ?? 0, $this->amount);
        $creditAllowed = $this->credit !== null && ! $this->credit['summary']['has_overdue'] && $this->credit['summary']['available'] >= $this->amount;
        $sale = $status === PosBillStatus::Completed ? $this->sale : null;
        $purchase = $sale === null ? null : WalletTransaction::query()->where('type', WalletTransactionType::Purchase->value)
            ->where('reference_type', $sale->getMorphClass())->where('reference_id', $sale->id)->first();

        return [
            'code' => $this->code,
            /** `wallet`: bayar dengan saldo. `credit`: kredit belanja potong gaji; pilih tenor saat menyetujui. */
            'type' => $this->type,
            'store_name' => (string) config('koperasi.store.name'),
            'cashier_name' => $this->cashier->name,
            'amount' => $this->amount,
            'status' => $status,
            'expires_at' => $this->expires_at->toIso8601String(),
            /**
             * Saldo yang akan dipakai = min(saldo, nominal tagihan); 0 untuk tagihan `credit`.
             *
             * @var int
             */
            'wallet_amount' => $walletAmount,
            /**
             * Sisa yang dibayar di kasir dengan tunai/QRIS (tagihan `credit`: 0, seluruhnya kredit).
             *
             * @var int
             */
            'remaining_amount' => $isCredit ? 0 : $this->amount - $walletAmount,
            'can_authorize' => $status === PosBillStatus::Waiting && ($isCredit ? $creditAllowed : $walletAmount > 0),
            /** Kredit belanja (hanya tagihan `credit`): limit anggota, tenor yang dipilih, dan rincian tiap pilihan tenor. */
            'credit' => ! $isCredit || $this->credit === null ? null : [
                /** @var int */
                'limit' => $this->credit['summary']['limit'],
                /**
                 * Sisa pokok kredit berjalan.
                 *
                 * @var int
                 */
                'used' => $this->credit['summary']['used'],
                /** @var int */
                'available' => $this->credit['summary']['available'],
                /**
                 * Ada angsuran menunggak: kredit baru ditolak.
                 *
                 * @var bool
                 */
                'has_overdue' => $this->credit['summary']['has_overdue'],
                /** Tenor yang disetujui; null sebelum disetujui. */
                'tenor' => $this->credit_tenor,
                /**
                 * Rincian angsuran per pilihan tenor; kirim `tenor` saat menyetujui.
                 *
                 * @var list<array{amount: int, tenor: int, service_rate_bp: int, monthly_service: int, total_service: int, total: int, installments: list<array{number: int, period: string, principal: int, service: int, total: int}>}>
                 */
                'options' => $this->credit['options'],
            ],
            /** Hasil pembayaran setelah kasir menyelesaikan penjualan (`completed`); null sebelumnya. */
            'completed' => $sale === null ? null : [
                /** Nomor struk. */
                'sale_number' => $sale->number,
                'sale_total' => $sale->total,
                /**
                 * Saldo yang terpakai.
                 *
                 * @var int
                 */
                'wallet_amount' => $walletAmount,
                /** Sisa saldo setelah pembayaran. */
                'balance_after' => $purchase?->balance_after,
                /** Nomor kredit belanja (tagihan `credit`). */
                'credit_number' => $isCredit ? $sale->storeCredit?->number : null,
            ],
        ];
    }
}
