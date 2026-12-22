<?php

namespace App\Http\Resources;

use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pembayaran angsuran kredit belanja.
 *
 * @mixin StoreCreditPayment
 */
class StoreCreditPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'store_credit_id' => $this->store_credit_id,
            /** `payroll_deduction` (potong gaji), `cash_installment` (tunai di kantor koperasi), atau `migration` (terbayar di PUSKOPAD sebelum impor). */
            'type' => $this->type,
            'principal' => $this->principal,
            'service' => $this->service,
            'amount' => $this->total(),
            'description' => $this->description,
            /** @var list<int> */
            'installment_numbers' => $this->installments->map(fn (StoreCreditInstallment $installment) => $installment->number)->values()->all(),
            /** Posting potong gaji asal pembayaran (`payroll_deduction`). */
            'savings_loan_posting_id' => $this->savings_loan_posting_id,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
