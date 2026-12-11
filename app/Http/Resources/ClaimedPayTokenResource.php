<?php

namespace App\Http\Resources;

use App\Models\WalletPayToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kode bayar yang ditebus kasir.
 *
 * @mixin WalletPayToken
 */
class ClaimedPayTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Kirim sebagai `payments[].pay_token_id` saat membuat penjualan. */
            'id' => $this->id,
            'status' => $this->effectiveStatus(),
            'member' => [
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ],
            /** Saldo yang akan dipakai (rupiah); kirim sebagai `payments[].amount` metode `wallet`. */
            'wallet_amount' => $this->claimed_amount,
            /** Batas waktu menyelesaikan penjualan dengan kode ini. */
            'claim_expires_at' => $this->claim_expires_at?->toIso8601String(),
        ];
    }
}
