<?php

namespace App\Http\Resources;

use App\Models\SavingsAccount;
use App\Services\LoanCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Simpanan satu anggota. Terpisah dari saldo belanja dan tidak dapat ditarik.
 *
 * @mixin SavingsAccount
 */
class SavingsAccountResource extends JsonResource
{
    /** @var array{eligible: bool, code: string|null, reason: string|null, plafon: int}|null */
    private ?array $eligibility = null;

    /**
     * @param  array{eligible: bool, code: string|null, reason: string|null, plafon: int}  $eligibility
     */
    public function withEligibility(array $eligibility): static
    {
        $this->eligibility = $eligibility;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'member' => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
                'work_unit' => $this->member->relationLoaded('workUnit') ? $this->member->workUnit->name : null,
                'status' => $this->member->status,
            ],
            /** Saldo per jenis simpanan (rupiah). */
            'balances' => [
                'pokok' => $this->balance_pokok,
                'wajib' => $this->balance_wajib,
                'sukarela' => $this->balance_sukarela,
            ],
            'total' => $this->total(),
            /**
             * Batas nominal pinjaman anggota ini: min(`plafon_max`, max(`plafon_base`, total simpanan × `plafon_multiplier`
             * dibulatkan ke bawah ke `plafon_rounding`)). Anggota dengan simpanan 0 tetap mendapat `plafon_base` (AR-18).
             *
             * @var int
             */
            'plafon' => app(LoanCalculator::class)->plafon($this->total()),
            /**
             * Hanya di detail: apakah anggota boleh mengajukan pinjaman baru; `code` = `LOAN_NOT_ELIGIBLE` bila tidak.
             *
             * @var array{eligible: bool, code: string|null, reason: string|null}
             */
            'loan_eligibility' => $this->when($this->eligibility !== null, fn () => [
                'eligible' => $this->eligibility['eligible'] ?? false,
                'code' => $this->eligibility['code'] ?? null,
                'reason' => $this->eligibility['reason'] ?? null,
            ]),
        ];
    }
}
