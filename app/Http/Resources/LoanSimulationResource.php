<?php

namespace App\Http\Resources;

use App\Services\LoanCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Rincian pinjaman sebelum diajukan (rupiah).
 *
 * @phpstan-import-type Simulation from LoanCalculator
 *
 * @property Simulation $resource
 */
class LoanSimulationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Pokok per angsuran, kecuali angsuran terakhir.
             *
             * @var int
             */
            'principal' => $this->resource['principal'],
            /**
             * Bunga flat per bulan.
             *
             * @var int
             */
            'interest' => $this->resource['interest'],
            /**
             * Angsuran per bulan (pokok + bunga), kecuali angsuran terakhir.
             *
             * @var int
             */
            'monthly' => $this->resource['monthly'],
            /**
             * Pokok angsuran terakhir (menampung selisih pembulatan).
             *
             * @var int
             */
            'last_principal' => $this->resource['last_principal'],
            /** @var int */
            'total_interest' => $this->resource['total_interest'],
            /**
             * Nominal pinjaman + total bunga.
             *
             * @var int
             */
            'total_payment' => $this->resource['total_payment'],
            /**
             * Dipotong saat pencairan.
             *
             * @var int
             */
            'admin_fee' => $this->resource['admin_fee'],
            /**
             * Dana yang diterima anggota (nominal − biaya admin).
             *
             * @var int
             */
            'net_disbursed' => $this->resource['net_disbursed'],
        ];
    }
}
