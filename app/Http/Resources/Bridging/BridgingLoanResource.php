<?php

namespace App\Http\Resources\Bridging;

use App\Models\Loan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pinjaman yang sudah cair untuk API bridging. Butuh `member` dan agregat `total_interest`, `installments_paid`.
 *
 * @mixin Loan
 */
class BridgingLoanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $totalInterest = (int) $this->getAttribute('total_interest');

        return [
            'id' => $this->id,
            /** Nomor pinjaman RST; dipakai di `GET /loans/{number}/installments`. */
            'number' => $this->number,
            /** Nomor pinjaman di sistem lama (pinjaman hasil migrasi). */
            'legacy_number' => $this->legacy_number,
            'member_id' => $this->member->id,
            'member_number' => $this->member->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $this->member->usipa_customer_id,
            /** Pokok pinjaman (rupiah). */
            'amount' => $this->amount,
            /** Jumlah angsuran (bulan). */
            'tenor' => $this->tenor,
            /** Bunga flat per bulan dari pokok, basis poin (100 = 1%). */
            'interest_rate_bp' => $this->interest_rate_bp,
            'admin_fee' => $this->admin_fee,
            /** Biaya asuransi; selalu 0 karena koperasi tidak memungut asuransi. */
            'insurance_fee' => 0,
            /** Jenis Bayar USIPA; selalu `PG` (potong gaji). */
            'usipa_payment_type' => 'PG',
            /** `active` (berjalan) atau `paid_off` (lunas). */
            'status' => $this->status,
            /** Jumlah bunga seluruh jadwal. */
            'total_interest' => $totalInterest,
            'principal_paid' => $this->principal_paid,
            'interest_paid' => $this->interest_paid,
            'remaining_principal' => $this->amount - $this->principal_paid,
            'remaining_interest' => $totalInterest - $this->interest_paid,
            /** Jumlah angsuran yang sudah dibayar. */
            'installments_paid' => (int) $this->getAttribute('installments_paid'),
            /** Waktu pengajuan (ISO 8601 UTC). */
            'submitted_at' => $this->submitted_at->toIso8601ZuluString(),
            /** Waktu pencairan (ISO 8601 UTC). */
            'disbursed_at' => $this->disbursed_at?->toIso8601ZuluString(),
            'paid_off_at' => $this->paid_off_at?->toIso8601ZuluString(),
            /** Waktu perubahan terakhir, termasuk karena pembayaran (ISO 8601 UTC). */
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }
}
