<?php

namespace App\Http\Resources\Bridging;

use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pembayaran angsuran kredit belanja untuk API bridging. Baris tidak pernah berubah.
 *
 * @mixin StoreCreditPayment
 */
class BridgingStoreCreditPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'credit_number' => $this->credit->number,
            'member_id' => $this->credit->member->id,
            'member_number' => $this->credit->member->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $this->credit->member->usipa_customer_id,
            /** `payroll_deduction` (potong gaji), `cash_installment` (tunai), atau `migration` (terbayar di sistem lama). */
            'type' => $this->type,
            'principal' => $this->principal,
            'service' => $this->service,
            'total' => $this->total(),
            'installment_numbers' => $this->installments->sortBy('number')->map(fn (StoreCreditInstallment $installment) => $installment->number)->values()->all(),
            'description' => $this->description,
            /** Waktu pembayaran dicatat (ISO 8601 UTC). */
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
