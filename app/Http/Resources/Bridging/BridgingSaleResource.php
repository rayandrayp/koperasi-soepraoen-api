<?php

namespace App\Http\Resources\Bridging;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\SalePayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transaksi penjualan toko untuk API bridging, tanpa rincian barang. Butuh `member`, `cashier`, `payments`, `reversal`,
 * dan agregat `cost`.
 *
 * @mixin Sale
 */
class BridgingSaleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cost = (int) $this->getAttribute('cost');
        $paid = fn (PaymentMethod $method): int => (int) $this->payments->first(fn (SalePayment $payment) => $payment->method === $method)?->amount;

        return [
            'id' => $this->id,
            /** Nomor struk. */
            'number' => $this->number,
            /** Waktu transaksi (ISO 8601 UTC); menentukan bulan laporannya. */
            'completed_at' => $this->completed_at->toIso8601ZuluString(),
            /** `kasir` atau `online`. */
            'source' => $this->source,
            /** `completed`, `voided` (dibatalkan), atau `returned` (diretur). Hanya `completed` yang dihitung di laporan. */
            'status' => $this->status,
            /** Waktu void atau retur (ISO 8601 UTC). */
            'reversed_at' => $this->reversal?->created_at->toIso8601ZuluString(),
            'cashier' => $this->cashier->name,
            /** Null untuk transaksi tanpa anggota. */
            'member_id' => $this->member?->id,
            'member_number' => $this->member?->member_number,
            'usipa_customer_id' => $this->member?->usipa_customer_id,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount_amount,
            'total' => $this->total,
            /** Jumlah per cara bayar; `transfer` = QRIS, `wallet` = saldo anggota, `credit` = kredit belanja, `coupon` 0 sampai fiturnya ada. */
            'payments' => [
                'cash' => $paid(PaymentMethod::Cash),
                'credit' => $paid(PaymentMethod::Credit),
                'coupon' => 0,
                'wallet' => $paid(PaymentMethod::Wallet),
                'transfer' => $paid(PaymentMethod::Qris),
            ],
            /** HPP: harga beli saat transaksi × qty. */
            'cost' => $cost,
            /** Jasa: total − HPP; 0 untuk transaksi yang dibatalkan atau diretur. */
            'service' => $this->status === SaleStatus::Completed ? $this->total - $cost : 0,
            /** Waktu perubahan terakhir, termasuk karena void atau retur (ISO 8601 UTC). */
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }
}
