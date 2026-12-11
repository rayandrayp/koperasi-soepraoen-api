<?php

namespace App\Http\Resources;

use App\Models\SavingsLoanPostingIssue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris realisasi yang tidak cocok dengan daftar potongan.
 *
 * @mixin SavingsLoanPostingIssue
 */
class SavingsLoanPostingIssueResource extends JsonResource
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
            'member_number' => $this->member_number,
            'name' => $this->name,
            /** Nilai asli kolom `terpotong`. */
            'raw_amount' => $this->raw_amount,
            'amount' => $this->amount,
            /** `unknown_member`, `duplicate`, `period_mismatch`, atau `invalid_amount`. */
            'issue' => $this->issue,
            'issue_label' => $this->issue->label(),
            'note' => $this->note,
        ];
    }
}
