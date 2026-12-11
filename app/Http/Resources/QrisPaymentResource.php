<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pembayaran QRIS dari sisi kasir.
 *
 * @mixin Payment
 */
class QrisPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Kirim sebagai `payments[].qris_payment_id` saat membuat penjualan. */
            'id' => $this->id,
            /** ID transaksi di gateway. */
            'order_id' => $this->order_id,
            'amount' => $this->amount,
            /** `pending` → `paid`; cabang `expired`, `cancelled`, `failed`. */
            'status' => $this->status,
            /** Isi QR untuk ditampilkan sebagai kode QR (bila gateway mengirimnya). */
            'qr_string' => $this->qr_string,
            /** URL gambar QR dari gateway (bila tersedia). Tampilkan salah satu: `qr_string` atau `qr_url`. */
            'qr_url' => $this->qr_url,
            'expires_at' => $this->expires_at->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            /** Nomor struk bila sudah dipakai untuk penjualan. */
            'sale_number' => $this->sale?->number,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
