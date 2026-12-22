<?php

namespace App\Http\Resources\Bridging;

use App\Models\SavingsTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Mutasi simpanan untuk API bridging. Baris tidak pernah berubah; koreksi muncul sebagai baris `reversal` baru.
 *
 * @mixin SavingsTransaction
 */
class BridgingSavingsTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->account->member;

        return [
            'id' => $this->id,
            /** Nomor bukti setoran sukarela tunai; null untuk mutasi lain. */
            'number' => $this->number,
            'member_id' => $member->id,
            'member_number' => $member->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $member->usipa_customer_id,
            /** `pokok`, `wajib`, atau `sukarela`. */
            'kind' => $this->kind,
            /** `opening_balance` (saldo awal dari sistem lama), `deposit` (setoran), atau `reversal` (koreksi). */
            'type' => $this->type,
            /** Rupiah; negatif untuk koreksi. */
            'amount' => $this->amount,
            /** Saldo jenis simpanan ini sesudah mutasi. */
            'balance_after' => $this->balance_after,
            /** Mutasi yang dikoreksi baris ini (`reversal`). */
            'reversed_transaction_id' => $this->reversed_transaction_id,
            'description' => $this->description,
            /** Waktu mutasi (ISO 8601 UTC). */
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
