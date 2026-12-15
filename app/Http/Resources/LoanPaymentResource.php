<?php

namespace App\Http\Resources;

use App\Models\LoanPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LoanPayment
 */
class LoanPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'loan_id' => $this->loan_id,
            /** `cash_installment` (angsuran tunai), `payroll_deduction` (potong gaji), `early_payoff` (pelunasan dipercepat), atau `migration` (terbayar di sistem lama). */
            'type' => $this->type,
            'principal' => $this->principal,
            'interest' => $this->interest,
            'amount' => $this->total(),
            'description' => $this->description,
            /**
             * Nomor angsuran yang dilunasi pembayaran ini.
             *
             * @var list<int>
             */
            'installment_numbers' => $this->installments()->pluck('number')->all(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
