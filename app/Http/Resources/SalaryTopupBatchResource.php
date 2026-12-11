<?php

namespace App\Http\Resources;

use App\Models\SalaryTopupBatch;
use App\Services\SalaryTopupService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Batch top-up potong gaji beserta angka rekonsiliasi.
 *
 * @mixin SalaryTopupBatch
 */
class SalaryTopupBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Periode `YYYY-MM`. */
            'period' => $this->period,
            /** Nama periode, mis. `Desember 2026`. */
            'period_name' => SalaryTopupService::periodName($this->period),
            /** Kosong untuk batch utama; terisi untuk batch susulan. */
            'label' => $this->label,
            /** `draft` → `confirmed`, atau `cancelled`. */
            'status' => $this->status,
            'original_filename' => $this->original_filename,
            'reconciliation' => [
                'total_rows' => $this->total_rows,
                'valid_rows' => $this->valid_rows,
                'invalid_rows' => $this->invalid_rows,
                /** Total saldo yang akan/telah dikredit (baris valid). */
                'total_credit' => $this->total_credit,
                /** Total nominal baris bermasalah (yang terbaca sebagai angka). */
                'total_invalid_amount' => $this->total_invalid_amount,
                /** Dana diterima dari instansi; diisi saat konfirmasi. */
                'funds_received' => $this->funds_received,
                /** Kelebihan dana = dana diterima − total kredit. */
                'surplus' => $this->funds_received === null ? null : $this->funds_received - $this->total_credit,
            ],
            'created_by' => new ActorResource($this->whenLoaded('creator')),
            'confirmed_by' => new ActorResource($this->whenLoaded('confirmer')),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
