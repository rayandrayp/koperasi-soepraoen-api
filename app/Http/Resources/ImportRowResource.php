<?php

namespace App\Http\Resources;

use App\Models\ImportRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ImportRow
 */
class ImportRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Nomor baris di berkas (baris judul = 1). */
            'row_number' => $this->row_number,
            'is_valid' => $this->is_valid,
            /** Nilai asli per kolom. @var array<string, string> */
            'raw' => $this->raw,
            /** @var list<string> */
            'errors' => $this->errors ?? [],
            /** ID data yang dibuat setelah commit. */
            'result_id' => $this->result_id,
        ];
    }
}
