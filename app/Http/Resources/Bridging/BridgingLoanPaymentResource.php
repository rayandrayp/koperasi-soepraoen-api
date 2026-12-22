<?php

namespace App\Http\Resources\Bridging;

use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pembayaran pinjaman untuk API bridging. Baris tidak pernah berubah.
 *
 * @mixin LoanPayment
 */
class BridgingLoanPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'loan_number' => $this->loan->number,
            'member_id' => $this->loan->member->id,
            'member_number' => $this->loan->member->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $this->loan->member->usipa_customer_id,
            /** `payroll_deduction` (potong gaji), `cash_installment` (tunai), `early_payoff` (pelunasan dipercepat), atau `migration` (terbayar di sistem lama). */
            'type' => $this->type,
            'principal' => $this->principal,
            'interest' => $this->interest,
            'total' => $this->total(),
            'installment_numbers' => $this->installments->sortBy('number')->map(fn (LoanInstallment $installment) => $installment->number)->values()->all(),
            'description' => $this->description,
            /** Waktu pembayaran (ISO 8601 UTC). */
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
