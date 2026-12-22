<?php

namespace App\Http\Resources;

use App\Models\SavingsLoanPosting;
use App\Services\SalaryTopupService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Potong gaji simpan pinjam satu periode: daftar potongan dan hasil rekonsiliasi.
 *
 * @mixin SavingsLoanPosting
 */
class SavingsLoanPostingResource extends JsonResource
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
            'period_name' => SalaryTopupService::periodName($this->period),
            /** `draft` (daftar potongan dibuat) → `reconciled` (realisasi diunggah) → `posted`; atau `cancelled`. */
            'status' => $this->status,
            /** Daftar potongan yang dikirim ke bagian keuangan. */
            'deduction' => [
                'member_count' => $this->member_count,
                'installment_count' => $this->installment_count,
                'wajib_total' => $this->wajib_total,
                'installment_total' => $this->installment_total,
                /** Jumlah angsuran kredit belanja di daftar. */
                'credit_installment_count' => $this->credit_installment_count,
                'credit_total' => $this->credit_total,
                /** Simpanan wajib + angsuran pinjaman + angsuran kredit belanja. */
                'total' => $this->deductionTotal(),
            ],
            /** Hasil rekonsiliasi realisasi; null sebelum berkas diunggah. */
            'realization' => $this->reconciled_at === null ? null : [
                'original_filename' => $this->original_filename,
                /** Total kolom `terpotong` di berkas (semua baris yang nominalnya terbaca). */
                'total_deducted' => $this->realization_total,
                /** Simpanan wajib yang dicatat saat posting. */
                'wajib' => $this->posted_wajib,
                /** Angsuran yang dicatat lunas saat posting. */
                'installments' => $this->posted_installments,
                /** Angsuran kredit belanja yang dicatat lunas saat posting. */
                'credits' => $this->posted_credits,
                /** Dana terpotong yang tidak dapat dialokasikan dan perlu diklarifikasi ke bagian keuangan. */
                'unallocated' => $this->unallocated_total,
                /** Anggota yang tidak terpotong penuh (sebagian, gagal, tidak ada, nominal tidak sesuai). */
                'failed_member_count' => $this->failed_member_count,
                /** Baris berkas yang tidak cocok dengan daftar potongan. */
                'issue_count' => $this->issue_count,
                'reconciled_by' => new ActorResource($this->whenLoaded('reconciler')),
                'reconciled_at' => $this->reconciled_at->toIso8601String(),
            ],
            'control_total' => $this->control_total,
            'created_by' => new ActorResource($this->whenLoaded('creator')),
            'created_at' => $this->created_at->toIso8601String(),
            'posted_by' => new ActorResource($this->whenLoaded('poster')),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
