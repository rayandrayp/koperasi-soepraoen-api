<?php

namespace App\Http\Resources;

use App\Models\CashShift;
use App\Services\CashShiftService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CashShift
 *
 * @phpstan-import-type ShiftSummary from CashShiftService
 */
class CashShiftResource extends JsonResource
{
    /** @var ShiftSummary|null */
    private ?array $summary = null;

    /**
     * @param  ShiftSummary  $summary
     */
    public function withSummary(array $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cashier' => new ActorResource($this->whenLoaded('user')),
            /** `open` atau `closed`. */
            'status' => $this->status,
            'opened_at' => $this->opened_at->toIso8601String(),
            'opening_cash' => $this->opening_cash,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'closed_by' => new ActorResource($this->whenLoaded('closer')),
            /** Dihitung server saat tutup: kas awal + tunai masuk − tunai keluar (void/retur). */
            'expected_cash' => $this->expected_cash,
            'counted_cash' => $this->counted_cash,
            /** Kas fisik − kas seharusnya. Negatif = kurang. */
            'cash_difference' => $this->cash_difference,
            'closing_note' => $this->closing_note,
            /**
             * Ringkasan shift (hanya pada detail, shift aktif, dan tutup shift). `payments` berisi total per metode
             * dari penjualan yang tidak di-void; `cash_out` = tunai keluar untuk void/retur yang diproses di shift ini
             * (termasuk porsi QRIS dan pembatalan pesanan QRIS yang dikembalikan tunai, `order_refunds_cash`); `qris_unallocated` = QRIS lunas yang belum dipakai penjualan.
             *
             * @var array{sales_count: int, sales_total: int, voided_count: int, voided_total: int, returns_count: int, returns_cash_refunded: int, order_refunds_cash: int, payments: array{cash: int, wallet: int, qris: int, credit: int}, qris_unallocated: array{count: int, amount: int}, cash_in: int, cash_out: int, expected_cash: int}|null
             */
            'summary' => $this->when($this->summary !== null, fn () => $this->summary),
        ];
    }
}
