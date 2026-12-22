<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\StoreCreditStatus;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\Sale;
use App\Models\SaleReversal;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kredit belanja potong gaji: batas kredit, jadwal angsuran (pokok + jasa flat dari pokok), dan pembuatan
 * serta pembatalan kredit bersama penjualannya. Terpisah dari saldo belanja dan pinjaman.
 *
 * @phpstan-type CreditSummary array{limit: int, limit_source: 'member'|'rank'|'default', used: int, available: int, has_overdue: bool}
 * @phpstan-type CreditInstallmentQuote array{number: int, period: string, principal: int, service: int, total: int}
 * @phpstan-type CreditQuote array{amount: int, tenor: int, service_rate_bp: int, monthly_service: int, total_service: int, total: int, installments: list<CreditInstallmentQuote>}
 */
class StoreCreditService
{
    public function __construct(private readonly LoanCalculator $calculator) {}

    /**
     * Batas kredit: batas khusus anggota, lalu batas pangkatnya, lalu batas bawaan.
     */
    public function limit(Member $member): int
    {
        return $member->credit_limit ?? $member->rank->credit_limit ?? max(0, (int) config('koperasi.store_credit.default_limit'));
    }

    /**
     * @return 'member'|'rank'|'default'
     */
    public function limitSource(Member $member): string
    {
        return match (true) {
            $member->credit_limit !== null => 'member',
            $member->rank?->credit_limit !== null => 'rank',
            default => 'default',
        };
    }

    /**
     * Terpakai = sisa pokok kredit aktif yang belum dibayar.
     *
     * @return CreditSummary
     */
    public function summary(Member $member): array
    {
        $limit = $this->limit($member);
        $used = (int) $this->unpaidInstallments($member)->sum('store_credit_installments.principal');

        return [
            'limit' => $limit,
            'limit_source' => $this->limitSource($member),
            'used' => $used,
            'available' => max(0, $limit - $used),
            'has_overdue' => $this->unpaidInstallments($member)->where('store_credit_installments.period', '<', SavingsLoanPeriods::overdueCutoff())->exists(),
        ];
    }

    /**
     * Limit anggota beserta aturan kredit baru (tenor dan persen jasa).
     *
     * @return array{summary: CreditSummary, tenors: list<int>, service_rate_bp: int}
     */
    public function overview(Member $member): array
    {
        return ['summary' => $this->summary($member), 'tenors' => $this->tenors(), 'service_rate_bp' => $this->serviceRateBp()];
    }

    /**
     * Anggota boleh memakai kredit sebesar $amount: akun aktif, tanpa tunggakan, dan dalam sisa limit.
     * Panggil setelah baris anggota dikunci agar dua kredit bersamaan tidak melewati limit.
     */
    public function assertCanUse(Member $member, int $amount): void
    {
        PayTokenService::assertActive($member);
        $summary = $this->summary($member);

        if ($summary['has_overdue']) {
            throw new BusinessException(ErrorCode::StoreCreditOverdue, 'Masih ada angsuran kredit belanja yang menunggak. Lunasi dulu sebelum kredit lagi.', 422);
        }

        if ($amount > $summary['available']) {
            throw new BusinessException(
                ErrorCode::StoreCreditLimitExceeded,
                sprintf('Sisa limit kredit Rp %s, kurang dari Rp %s.', self::rupiah($summary['available']), self::rupiah($amount)),
                422,
            );
        }
    }

    /**
     * @return list<int>
     */
    public function tenors(): array
    {
        return array_values(array_filter((array) config('koperasi.store_credit.tenors'), fn ($tenor) => is_int($tenor) && $tenor > 0));
    }

    public function serviceRateBp(): int
    {
        return max(0, (int) config('koperasi.store_credit.service_rate_bp'));
    }

    /**
     * Rincian angsuran untuk nominal dan tenor ini, mulai periode potong gaji berikutnya yang belum dikirim
     * ke bagian keuangan. Null bila tenor tidak tersedia atau nominal terlalu kecil untuk dibagi ke tenor itu.
     *
     * @return CreditQuote|null
     */
    public function quote(int $amount, int $tenor): ?array
    {
        $principals = in_array($tenor, $this->tenors(), true) ? $this->calculator->splitPrincipal($amount, $tenor) : null;
        if ($principals === null) {
            return null;
        }

        $rate = $this->serviceRateBp();
        $service = LoanCalculator::percentOf($amount, $rate);
        $installments = array_map(fn (array $row) => [
            'number' => $row['number'],
            'period' => $row['period'],
            'principal' => $row['principal'],
            'service' => $row['interest'],
            'total' => $row['principal'] + $row['interest'],
        ], $this->calculator->schedule($principals, $service, SavingsLoanPeriods::firstInstallment()));

        return [
            'amount' => $amount,
            'tenor' => $tenor,
            'service_rate_bp' => $rate,
            'monthly_service' => $service,
            'total_service' => $service * $tenor,
            'total' => $amount + $service * $tenor,
            'installments' => $installments,
        ];
    }

    /**
     * Membuat kredit untuk penjualan ini. Dipanggil di dalam transaksi penjualan, setelah assertCanUse.
     */
    public function create(Sale $sale, Member $member, int $amount, int $tenor, string $number): StoreCredit
    {
        $quote = $this->quote($amount, $tenor);
        if ($quote === null) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Kredit Rp '.self::rupiah($amount)." tidak dapat dibagi ke {$tenor} bulan.", 422);
        }

        $credit = StoreCredit::create([
            'number' => $number,
            'member_id' => $member->id,
            'sale_id' => $sale->id,
            'amount' => $amount,
            'tenor' => $tenor,
            'service_rate_bp' => $quote['service_rate_bp'],
            'total_service' => $quote['total_service'],
            'status' => StoreCreditStatus::Active,
        ]);

        foreach ($quote['installments'] as $row) {
            $credit->installments()->create([
                'number' => $row['number'],
                'period' => $row['period'],
                'principal' => $row['principal'],
                'service' => $row['service'],
            ]);
        }

        return $credit;
    }

    /**
     * Membatalkan kredit penjualan yang di-void atau diretur. Sisa angsuran tidak lagi ditagih.
     */
    public function cancelForReversal(StoreCredit $credit, SaleReversal $reversal): void
    {
        $credit->update([
            'status' => StoreCreditStatus::Cancelled,
            'sale_reversal_id' => $reversal->id,
            'cancelled_at' => now(),
        ]);
    }

    /**
     * @return Builder<StoreCreditInstallment>
     */
    private function unpaidInstallments(Member $member): Builder
    {
        return StoreCreditInstallment::query()
            ->join('store_credits', 'store_credits.id', '=', 'store_credit_installments.store_credit_id')
            ->where('store_credits.member_id', $member->id)
            ->where('store_credits.status', StoreCreditStatus::Active->value)
            ->whereNull('store_credit_installments.paid_at');
    }

    private static function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
