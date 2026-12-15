<?php

namespace App\Http\Resources;

use App\Enums\PosBillStatus;
use App\Enums\WalletTransactionType;
use App\Models\PosBill;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * QR tagihan dari sisi anggota yang memindainya.
 *
 * @mixin PosBill
 */
class PosBillScanResource extends JsonResource
{
    public function __construct(PosBill $resource, private readonly ?Wallet $wallet = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->effectiveStatus();
        $walletAmount = $this->wallet_amount ?? min($this->wallet->balance ?? 0, $this->amount);
        $sale = $status === PosBillStatus::Completed ? $this->sale : null;
        $purchase = $sale === null ? null : WalletTransaction::query()->where('type', WalletTransactionType::Purchase->value)
            ->where('reference_type', $sale->getMorphClass())->where('reference_id', $sale->id)->first();

        return [
            'code' => $this->code,
            'store_name' => (string) config('koperasi.store.name'),
            'cashier_name' => $this->cashier->name,
            'amount' => $this->amount,
            'status' => $status,
            'expires_at' => $this->expires_at->toIso8601String(),
            /**
             * Saldo yang akan dipakai = min(saldo, nominal tagihan).
             *
             * @var int
             */
            'wallet_amount' => $walletAmount,
            /**
             * Sisa yang dibayar di kasir dengan tunai/QRIS.
             *
             * @var int
             */
            'remaining_amount' => $this->amount - $walletAmount,
            'can_authorize' => $status === PosBillStatus::Waiting && $walletAmount > 0,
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
            ],
        ];
    }
}
