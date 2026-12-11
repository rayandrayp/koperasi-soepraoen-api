<?php

namespace App\Http\Resources;

use App\Enums\PayTokenStatus;
use App\Enums\WalletTransactionType;
use App\Models\WalletPayToken;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kode bayar dari sisi anggota (untuk ditampilkan dan dipantau statusnya).
 *
 * @mixin WalletPayToken
 */
class PayTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->effectiveStatus();
        $purchase = $status === PayTokenStatus::Used && $this->sale_id !== null
            ? WalletTransaction::query()->where('type', WalletTransactionType::Purchase->value)
                ->where('reference_type', 'sale')->where('reference_id', $this->sale_id)->first()
            : null;

        return [
            'id' => $this->id,
            /** Hanya ditampilkan selama kode masih bisa dipindai. */
            'code' => $status === PayTokenStatus::Active ? $this->code : null,
            /** `active` → `claimed` (kasir sedang memproses) → `used` / `cancelled` / `expired`. */
            'status' => $status,
            'expires_at' => $this->expires_at->toIso8601String(),
            'used' => $status !== PayTokenStatus::Used ? null : [
                'sale_number' => $this->sale?->number,
                'sale_total' => $this->sale?->total,
                'wallet_amount' => $this->claimed_amount,
                'balance_after' => $purchase?->balance_after,
            ],
        ];
    }
}
