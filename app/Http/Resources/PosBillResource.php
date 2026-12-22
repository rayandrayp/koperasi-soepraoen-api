<?php

namespace App\Http\Resources;

use App\Enums\PosBillStatus;
use App\Models\PosBill;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * QR tagihan dari sisi kasir.
 *
 * @mixin PosBill
 */
class PosBillResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->effectiveStatus();

        return [
            /** Kirim sebagai `payments[].pos_bill_id` saat membuat penjualan. */
            'id' => $this->id,
            /** Isi QR yang dipindai aplikasi anggota. */
            'code' => $this->code,
            /** `wallet` (saldo) atau `credit` (kredit belanja). */
            'type' => $this->type,
            'amount' => $this->amount,
            /** `waiting` → `authorized` → `completed`; cabang `cancelled`, `expired`. */
            'status' => $status,
            'expires_at' => $this->expires_at->toIso8601String(),
            'member' => $this->member === null ? null : [
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ],
            /** Saldo yang disetujui anggota; kirim sebagai `payments[].amount` metode `wallet`. */
            'wallet_amount' => $this->wallet_amount,
            /** Kredit yang disetujui anggota; kirim sebagai `payments[].amount` metode `credit`. */
            'credit_amount' => $this->credit_amount,
            /** Tenor kredit pilihan anggota (bulan). */
            'credit_tenor' => $this->credit_tenor,
            /** Sisa yang harus dibayar dengan metode lain. */
            'remaining_amount' => match (true) {
                $this->credit_amount !== null => $this->amount - $this->credit_amount,
                $this->wallet_amount !== null => $this->amount - $this->wallet_amount,
                default => null,
            },
            'authorization_expires_at' => $status === PosBillStatus::Authorized ? $this->authorization_expires_at?->toIso8601String() : null,
            'sale_number' => $this->sale?->number,
        ];
    }
}
