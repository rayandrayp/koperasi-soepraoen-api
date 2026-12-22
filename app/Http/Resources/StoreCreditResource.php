<?php

namespace App\Http\Resources;

use App\Enums\StoreCreditStatus;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Services\SavingsLoanPeriods;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kredit belanja potong gaji dari satu penjualan kasir.
 *
 * @mixin StoreCredit
 */
class StoreCreditResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $active = $this->status === StoreCreditStatus::Active;

        return [
            'id' => $this->id,
            /** Nomor kredit, mis. `KRD-2612-0001`. */
            'number' => $this->number,
            'member' => $this->whenLoaded('member', fn () => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ]),
            /** Penjualan asal kredit; null untuk kredit lama hasil impor. */
            'sale' => $this->whenLoaded('sale', fn () => $this->sale === null ? null : ['id' => $this->sale->id, 'number' => $this->sale->number]),
            /** Nomor kredit di sistem PUSKOPAD (kredit hasil impor). */
            'legacy_number' => $this->legacy_number,
            /** Pokok kredit (rupiah). */
            'amount' => $this->amount,
            /** Tenor (bulan). */
            'tenor' => $this->tenor,
            /** Jasa flat per bulan dari pokok saat kredit dibuat (basis poin, 100 = 1%). */
            'service_rate_bp' => $this->service_rate_bp,
            'total_service' => $this->total_service,
            /** Pokok + total jasa. */
            'total' => $this->amount + $this->total_service,
            /** Pokok yang sudah dibayar. */
            'principal_paid' => $this->principal_paid,
            /** `active` (berjalan), `paid_off` (lunas), atau `cancelled` (penjualannya di-void/diretur). */
            'status' => $this->status,
            /** Sisa pokok + jasa yang belum dibayar (0 bila dibatalkan). */
            'outstanding' => $this->whenLoaded('installments', fn () => $active
                ? (int) $this->installments->whereNull('paid_at')->sum(fn (StoreCreditInstallment $i) => $i->total())
                : 0),
            /** @var list<array{number: int, period: string, principal: int, service: int, total: int, paid_at: string|null, is_overdue: bool, deduction_failure: string|null}> */
            'installments' => $this->whenLoaded('installments', fn () => $this->installments->map(fn (StoreCreditInstallment $installment) => [
                'number' => $installment->number,
                /** Periode potong gaji (YYYY-MM). */
                'period' => $installment->period,
                'principal' => $installment->principal,
                'service' => $installment->service,
                'total' => $installment->total(),
                'paid_at' => $installment->paid_at?->toIso8601String(),
                /** Belum dibayar dan periodenya sudah lewat atau sudah diposting. */
                'is_overdue' => $active && $installment->paid_at === null && $installment->period < $cutoff,
                /** Alasan gagal potong gaji dari realisasi bagian keuangan. */
                'deduction_failure' => $installment->deduction_failure,
            ])->all()),
            /** Riwayat pembayaran (hanya di detail). */
            'payments' => StoreCreditPaymentResource::collection($this->whenLoaded('payments')),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'paid_off_at' => $this->paid_off_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
