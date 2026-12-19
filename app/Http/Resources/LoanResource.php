<?php

namespace App\Http\Resources;

use App\Enums\LoanPaymentType;
use App\Enums\LoanStatus;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Services\LoanCalculator;
use App\Services\SavingsLoanPeriods;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pinjaman anggota. Ringkasan angsuran dihitung dari jadwal; `installments` dan `payments` hanya di detail.
 *
 * @mixin Loan
 */
class LoanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $installments = $this->installments;
        $unpaid = $installments->filter(fn (LoanInstallment $installment) => $installment->paid_at === null)->values();
        $overdue = $unpaid->filter(fn (LoanInstallment $installment) => $installment->period < $cutoff);
        /** @var LoanInstallment|null $next */
        $next = $unpaid->first();
        /** @var LoanInstallment|null $first */
        $first = $installments->first();

        return [
            'id' => $this->id,
            /** Mis. `PJM-2612-001`; pinjaman hasil migrasi `PJM-L<impor>-<baris>`. */
            'number' => $this->number,
            'member' => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ],
            'amount' => $this->amount,
            /** Jangka waktu (bulan). */
            'tenor' => $this->tenor,
            /** Bunga flat per bulan dalam basis poin (100 = 1%), disalin saat pengajuan. */
            'interest_rate_bp' => $this->interest_rate_bp,
            'admin_fee' => $this->admin_fee,
            /** Dana yang diterima anggota (nominal − biaya admin). */
            'net_disbursed' => $this->amount - $this->admin_fee,
            'purpose' => $this->purpose,
            /** `submitted` (menunggu persetujuan), `active` (berjalan), `paid_off` (lunas), `rejected` (ditolak). */
            'status' => $this->status,
            /**
             * Angsuran per bulan (angsuran pertama; angsuran terakhir bisa sedikit berbeda karena pembulatan). Sebelum disetujui
             * (atau bila ditolak): perkiraan dengan rumus yang sama dengan simulasi, memakai bunga yang disalin saat pengajuan.
             *
             * @var int
             */
            'monthly_installment' => app(LoanCalculator::class)->monthlyInstallment($this->resource),
            /**
             * Total bunga sepanjang tenor. Dari jadwal angsuran bila sudah ada; sebelum disetujui (atau bila ditolak):
             * bunga per bulan × tenor dengan bunga yang disalin saat pengajuan.
             *
             * @var int
             */
            'total_interest' => $installments->isNotEmpty()
                ? $installments->sum(fn (LoanInstallment $installment) => $installment->interest)
                : LoanCalculator::percentOf($this->amount, $this->interest_rate_bp) * $this->tenor,
            'principal_paid' => $this->principal_paid,
            'interest_paid' => $this->interest_paid,
            'remaining_principal' => $this->amount - $this->principal_paid,
            /**
             * Total angsuran (pokok + bunga) yang belum dibayar menurut jadwal.
             *
             * @var int
             */
            'remaining_total' => $unpaid->sum(fn (LoanInstallment $installment) => $installment->total()),
            'paid_count' => $installments->count() - $unpaid->count(),
            /**
             * Periode potong gaji angsuran ke-1 (YYYY-MM). Untuk pengajuan `submitted`: periode yang dipakai bila disetujui
             * sekarang (bulan berikutnya bila daftar potongan bulan berjalan sudah dibuat). Null untuk pinjaman ditolak.
             */
            'first_installment_period' => match (true) {
                $this->status === LoanStatus::Submitted => $this->projectedFirstPeriod($request),
                $this->status === LoanStatus::Rejected => null,
                default => $first?->period,
            },
            /**
             * Angsuran tertua yang belum dibayar; null bila tidak ada.
             *
             * @var array{number: int, period: string, amount: int}|null
             */
            'next_installment' => $next === null ? null : [
                'number' => $next->number,
                'period' => $next->period,
                'amount' => $next->total(),
            ],
            /** Angsuran belum dibayar yang periodenya sudah lewat atau sudah diposting (gagal potong). */
            'overdue_count' => $overdue->count(),
            /** @var int */
            'overdue_amount' => $overdue->sum(fn (LoanInstallment $installment) => $installment->total()),
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decided_by' => $this->decided_by === null ? null : new ActorResource($this->decider),
            'reject_reason' => $this->reject_reason,
            'disbursement' => $this->disbursed_at === null ? null : [
                /** `transfer` atau `cash`; null untuk pinjaman hasil migrasi. */
                'method' => $this->disbursement_method,
                'reference' => $this->disbursement_reference,
                'disbursed_at' => $this->disbursed_at->toIso8601String(),
            ],
            'paid_off_at' => $this->paid_off_at?->toIso8601String(),
            /** Pinjaman berjalan yang dipindahkan dari sistem lama. */
            'is_migrated' => $this->import_batch_id !== null,
            'legacy_number' => $this->legacy_number,
            /**
             * Jadwal angsuran. `period` = periode potong gaji (YYYY-MM); `is_overdue` = belum dibayar dan periodenya sudah
             * lewat atau sudah diposting; `paid_via` = cara bayar (`payroll` potong gaji, `cash`, `payoff` pelunasan
             * dipercepat, `migration`), null bila belum dibayar; `deduction_failure` = alasan gagal potong gaji dari
             * realisasi bagian keuangan.
             *
             * @var list<array{number: int, period: string, principal: int, interest: int, amount: int, paid_at: string|null, loan_payment_id: int|null, is_overdue: bool, paid_via: 'payroll'|'cash'|'payoff'|'migration'|null, deduction_failure: string|null}>
             */
            'installments' => $this->when($this->relationLoaded('payments'), fn () => $installments->map(fn (LoanInstallment $installment) => [
                'number' => $installment->number,
                'period' => $installment->period,
                'principal' => $installment->principal,
                'interest' => $installment->interest,
                'amount' => $installment->total(),
                'paid_at' => $installment->paid_at?->toIso8601String(),
                'loan_payment_id' => $installment->loan_payment_id,
                'is_overdue' => $installment->paid_at === null && $installment->period < $cutoff,
                'paid_via' => $installment->loan_payment_id === null ? null : match ($this->payments->firstWhere('id', $installment->loan_payment_id)?->type) {
                    LoanPaymentType::PayrollDeduction => 'payroll',
                    LoanPaymentType::CashInstallment => 'cash',
                    LoanPaymentType::EarlyPayoff => 'payoff',
                    LoanPaymentType::Migration => 'migration',
                    null => null,
                },
                'deduction_failure' => $installment->deduction_failure,
            ])->all()),
            'payments' => LoanPaymentResource::collection($this->whenLoaded('payments')),
        ];
    }

    /**
     * Dihitung sekali per permintaan, karena daftar pinjaman bisa memuat banyak pengajuan.
     */
    private function projectedFirstPeriod(Request $request): string
    {
        $period = $request->attributes->get('loans.first_installment_period');
        if (! is_string($period)) {
            $period = SavingsLoanPeriods::firstInstallment();
            $request->attributes->set('loans.first_installment_period', $period);
        }

        return $period;
    }
}
