<?php

namespace App\Http\Resources;

use App\Services\StoreCreditService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Limit kredit belanja anggota dan aturan yang berlaku saat ini.
 *
 * @phpstan-import-type CreditSummary from StoreCreditService
 *
 * @property array{summary: CreditSummary, tenors: list<int>, service_rate_bp: int} $resource
 */
class StoreCreditSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = $this->resource['summary'];

        return [
            /**
             * Limit efektif (rupiah).
             *
             * @var int
             */
            'limit' => $summary['limit'],
            /**
             * Asal limit: `member` (batas khusus anggota), `rank` (batas pangkat), atau `default` (batas bawaan).
             *
             * @var 'member'|'rank'|'default'
             */
            'limit_source' => $summary['limit_source'],
            /**
             * Sisa pokok kredit berjalan yang belum dibayar.
             *
             * @var int
             */
            'used' => $summary['used'],
            /**
             * Limit − terpakai, minimal 0.
             *
             * @var int
             */
            'available' => $summary['available'],
            /**
             * Ada angsuran menunggak; kredit baru ditolak sampai dilunasi.
             *
             * @var bool
             */
            'has_overdue' => $summary['has_overdue'],
            /**
             * Pilihan tenor (bulan).
             *
             * @var list<int>
             */
            'tenors' => $this->resource['tenors'],
            /**
             * Jasa flat per bulan dari pokok untuk kredit baru (basis poin, 100 = 1%).
             *
             * @var int
             */
            'service_rate_bp' => $this->resource['service_rate_bp'],
        ];
    }
}
