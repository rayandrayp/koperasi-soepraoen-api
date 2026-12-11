<?php

namespace App\Http\Resources;

use App\Models\SalaryTopupItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalaryTopupItem
 */
class SalaryTopupItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nomor baris di berkas (baris judul = 1). */
            'row_number' => $this->row_number,
            /** Nilai asli per kolom. @var array<string, string> */
            'raw' => $this->raw,
            'member' => $this->whenLoaded('member', fn () => $this->member === null ? null : [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ]),
            'amount' => $this->amount,
            'is_valid' => $this->is_valid,
            /** Alasan baris bermasalah; baris ini tidak dikredit. */
            'errors' => $this->errors ?? [],
            /** Perbedaan yang tidak menghalangi kredit (nama, unit kerja, nominal bulanan). */
            'warnings' => $this->warnings ?? [],
            /** Mutasi saldo yang dibuat saat konfirmasi. */
            'wallet_transaction_id' => $this->wallet_transaction_id,
        ];
    }
}
