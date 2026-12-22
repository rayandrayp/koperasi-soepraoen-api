<?php

namespace App\Http\Resources;

use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kwitansi pembayaran angsuran kredit belanja untuk dicetak frontend.
 *
 * @mixin StoreCreditPayment
 */
class StoreCreditPaymentReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $remaining = $this->credit->installments->filter(
            fn (StoreCreditInstallment $installment) => $installment->store_credit_payment_id === null || $installment->store_credit_payment_id > $this->id,
        );

        return [
            'store' => [
                'cooperative_name' => (string) config('koperasi.store.cooperative_name'),
                'name' => (string) config('koperasi.store.name'),
                'address' => (string) config('koperasi.store.address'),
                'phone' => (string) config('koperasi.store.phone'),
            ],
            'id' => $this->id,
            'type' => $this->type,
            /** Waktu pembayaran (UTC); tampilkan dalam zona waktu toko. */
            'paid_at' => $this->created_at->toIso8601String(),
            /** Petugas yang mencatat; null untuk pembayaran tanpa petugas. */
            'officer_name' => $this->user?->name,
            'member' => [
                'member_number' => $this->credit->member->member_number,
                'name' => $this->credit->member->name,
            ],
            'credit' => [
                'number' => $this->credit->number,
                'legacy_number' => $this->credit->legacy_number,
                'amount' => $this->credit->amount,
                'tenor' => $this->credit->tenor,
            ],
            /** @var list<array{number: int, period: string, principal: int, service: int, total: int}> */
            'installments' => $this->installments->sortBy('number')->values()->map(fn (StoreCreditInstallment $installment) => [
                'number' => $installment->number,
                'period' => $installment->period,
                'principal' => $installment->principal,
                'service' => $installment->service,
                'total' => $installment->total(),
            ])->all(),
            'principal' => $this->principal,
            'service' => $this->service,
            'total' => $this->total(),
            /** Sisa hutang kredit sesudah pembayaran ini (pokok dan jasa angsuran yang belum terbayar saat itu). */
            'remaining' => [
                'installments' => $remaining->count(),
                'principal' => (int) $remaining->sum('principal'),
                'service' => (int) $remaining->sum('service'),
                'total' => (int) $remaining->sum(fn (StoreCreditInstallment $installment) => $installment->total()),
            ],
        ];
    }
}
