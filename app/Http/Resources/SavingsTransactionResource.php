<?php

namespace App\Http\Resources;

use App\Models\SavingsLoanPosting;
use App\Models\SavingsTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SavingsTransaction
 */
class SavingsTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** `pokok`, `wajib`, atau `sukarela`. */
            'kind' => $this->kind,
            /** `opening_balance` (migrasi), `deposit` (setoran), atau `reversal` (koreksi mutasi yang salah). */
            'type' => $this->type,
            /** Nomor bukti setoran sukarela tunai, mis. `SKR-20261215-0001`; null untuk mutasi lain. */
            'number' => $this->number,
            /**
             * Periode potong gaji (YYYY-MM) untuk simpanan wajib hasil posting potong gaji; null untuk mutasi lain.
             *
             * @var string|null
             */
            'period' => $this->reference_type === 'savings_loan_posting' && $this->reference instanceof SavingsLoanPosting ? $this->reference->period : null,
            /** Positif = setoran, negatif = koreksi (rupiah). */
            'amount' => $this->amount,
            /** Saldo jenis simpanan ini setelah mutasi. */
            'balance_after' => $this->balance_after,
            'description' => $this->description,
            /** Mutasi yang dikoreksi oleh baris ini (`reversal`). */
            'reversed_transaction_id' => $this->reversed_transaction_id,
            /** `true` bila mutasi ini sudah dikoreksi. Hanya untuk admin. */
            'is_reversed' => $this->when($this->relationLoaded('reversal'), fn () => $this->reversal !== null),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
