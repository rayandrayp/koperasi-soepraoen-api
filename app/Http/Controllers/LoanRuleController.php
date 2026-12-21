<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Requests\SavingsLoan\LoanSimulationRequest;
use App\Http\Resources\LoanSimulationResource;
use App\Services\LoanCalculator;
use Illuminate\Http\JsonResponse;

/**
 * Aturan dan simulasi pinjaman, untuk anggota dan admin. Angka mengikuti konfigurasi server.
 */
class LoanRuleController extends Controller
{
    public function __construct(private readonly LoanCalculator $calculator) {}

    /**
     * Aturan simpan pinjam
     *
     * Persen dalam basis poin (100 = 1%). Plafon = min(`plafon_max`, max(`plafon_base`, total simpanan ×
     * `plafon_multiplier` dibulatkan ke bawah ke `plafon_rounding`)). Simpanan bukan syarat mengajukan: setiap anggota
     * aktif mendapat paling sedikit `plafon_base` (tidak pernah kurang dari `min_amount`).
     */
    public function rules(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'savings' => [
                'principal_amount' => (int) config('koperasi.savings_loan.principal_amount'),
                'mandatory_monthly' => (int) config('koperasi.savings_loan.mandatory_monthly'),
            ],
            'loan' => [
                'interest_rate_bp' => $this->calculator->interestRateBp(),
                'admin_fee_bp' => (int) config('koperasi.savings_loan.admin_fee_bp'),
                /** @var list<int> */
                'tenors' => $this->calculator->tenors(),
                'min_amount' => $this->calculator->minAmount(),
                /** Plafon setiap anggota aktif berapa pun simpanannya; sudah tidak kurang dari `min_amount`. */
                'plafon_base' => $this->calculator->plafonBase(),
                'plafon_multiplier' => (int) config('koperasi.savings_loan.plafon_multiplier'),
                'plafon_max' => (int) config('koperasi.savings_loan.plafon_max'),
                'plafon_rounding' => (int) config('koperasi.savings_loan.plafon_rounding'),
                'early_payoff_interest_months' => (int) config('koperasi.savings_loan.early_payoff_interest_months'),
            ],
        ]]);
    }

    /**
     * Simulasi angsuran
     *
     * Rincian sebelum mengajukan: pokok dan bunga per bulan, total bunga, biaya admin, dan dana diterima.
     * Tidak memeriksa plafon atau tenor yang tersedia (diperiksa saat pengajuan).
     */
    public function simulate(LoanSimulationRequest $request): LoanSimulationResource
    {
        $simulation = $this->calculator->simulate($request->integer('amount'), $request->integer('tenor'));

        if ($simulation === null) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Nominal terlalu kecil untuk jangka waktu ini.', 422, [
                'amount' => ['Nominal terlalu kecil untuk jangka waktu ini.'],
            ]);
        }

        return new LoanSimulationResource($simulation);
    }
}
