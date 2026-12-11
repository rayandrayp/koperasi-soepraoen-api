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
            /** Sisa yang harus dibayar dengan metode lain. */
            'remaining_amount' => $this->wallet_amount === null ? null : $this->amount - $this->wallet_amount,
            'authorization_expires_at' => $status === PosBillStatus::Authorized ? $this->authorization_expires_at?->toIso8601String() : null,
            'sale_number' => $this->sale?->number,
        ];
    }
}
