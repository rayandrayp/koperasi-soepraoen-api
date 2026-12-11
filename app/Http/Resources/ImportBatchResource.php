<?php

namespace App\Http\Resources;

use App\Models\ImportBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ImportBatch
 */
class ImportBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'original_filename' => $this->original_filename,
            'total_rows' => $this->total_rows,
            'valid_rows' => $this->valid_rows,
            'invalid_rows' => $this->invalid_rows,
            /** Impor saldo awal, simpanan awal, dan pinjaman lama: total baris valid (saldo, total simpanan, atau sisa pokok; rupiah). */
            'total_amount' => $this->total_amount,
            /** Impor saldo awal, simpanan awal, dan pinjaman lama: total kontrol yang diisi saat commit. */
            'control_total' => $this->control_total,
            'created_by' => $this->created_by,
            'committed_by' => $this->committed_by,
            'committed_at' => $this->committed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
