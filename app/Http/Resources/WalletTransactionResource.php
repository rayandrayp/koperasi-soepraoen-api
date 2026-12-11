<?php

namespace App\Http\Resources;

use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WalletTransaction
 */
class WalletTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** `opening_balance`, `topup_salary`, `purchase`, `refund`, atau `adjustment`. */
            'type' => $this->type,
            /** Positif = saldo bertambah, negatif = berkurang (rupiah). */
            'amount' => $this->amount,
            'balance_after' => $this->balance_after,
            'description' => $this->description,
            'reference' => $this->reference_type === null ? null : [
                /** `sale`, `sale_reversal`, atau `import_batch`. */
                'type' => $this->reference_type,
                'id' => $this->reference_id,
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
