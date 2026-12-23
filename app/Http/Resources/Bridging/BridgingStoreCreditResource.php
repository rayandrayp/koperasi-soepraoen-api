<?php

namespace App\Http\Resources\Bridging;

use App\Enums\StoreCreditStatus;
use App\Models\StoreCredit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kredit belanja untuk API bridging. Butuh `member`, `sale`, dan agregat `service_paid`, `installments_paid`.
 *
 * @mixin StoreCredit
 */
class BridgingStoreCreditResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $servicePaid = (int) $this->getAttribute('service_paid');
        $active = $this->status === StoreCreditStatus::Active;

        return [
            'id' => $this->id,
            /** Nomor kredit RST; dipakai di `GET /store/credits/{number}/installments`. */
            'number' => $this->number,
            /** Nomor kredit di sistem PUSKOPAD (kredit hasil impor). */
            'legacy_number' => $this->legacy_number,
            /** Nomor struk asal kredit, sama dengan `number` di `GET /store/sales`; null untuk kredit hasil impor. */
            'sale_number' => $this->sale?->number,
            'member_id' => $this->member->id,
            'member_number' => $this->member->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $this->member->usipa_customer_id,
            /** Pokok kredit (rupiah). */
            'amount' => $this->amount,
            /** Jumlah angsuran (bulan). */
            'tenor' => $this->tenor,
            /** Jasa flat per bulan dari pokok, basis poin (100 = 1%). */
            'service_rate_bp' => $this->service_rate_bp,
            /** Jumlah jasa seluruh jadwal. */
            'total_service' => $this->total_service,
            /** `active` (berjalan), `paid_off` (lunas), atau `cancelled` (penjualannya di-void atau diretur). */
            'status' => $this->status,
            'principal_paid' => $this->principal_paid,
            'service_paid' => $servicePaid,
            /** Sisa pokok; 0 bila dibatalkan. */
            'remaining_principal' => $active ? $this->amount - $this->principal_paid : 0,
            /** Sisa jasa; 0 bila dibatalkan. */
            'remaining_service' => $active ? $this->total_service - $servicePaid : 0,
            /** Jumlah angsuran yang sudah dibayar. */
            'installments_paid' => (int) $this->getAttribute('installments_paid'),
            /** Waktu kredit dibuat (ISO 8601 UTC); untuk kredit hasil impor, tanggal kredit di sistem lama. */
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'paid_off_at' => $this->paid_off_at?->toIso8601ZuluString(),
            'cancelled_at' => $this->cancelled_at?->toIso8601ZuluString(),
            /** Waktu perubahan terakhir, termasuk karena pembayaran atau pembatalan (ISO 8601 UTC). */
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }
}
