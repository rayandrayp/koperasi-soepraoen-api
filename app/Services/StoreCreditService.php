<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\StoreCreditPaymentType;
use App\Enums\StoreCreditStatus;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\Sale;
use App\Models\SaleReversal;
use App\Models\SavingsLoanPosting;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Kredit belanja potong gaji: batas kredit, jadwal angsuran (pokok + jasa flat dari pokok), pembuatan dan
 * pembatalan kredit bersama penjualannya, serta pembayaran angsuran (potong gaji atau tunai). Terpisah dari
 * saldo belanja dan pinjaman.
 *
 * @phpstan-type CreditSummary array{limit: int, limit_source: 'member'|'rank'|'default', used: int, available: int, has_overdue: bool}
 * @phpstan-type CreditInstallmentQuote array{number: int, period: string, principal: int, service: int, total: int}
 * @phpstan-type CreditQuote array{amount: int, tenor: int, service_rate_bp: int, monthly_service: int, total_service: int, total: int, installments: list<CreditInstallmentQuote>}
 */
class StoreCreditService
{
    public function __construct(
        private readonly LoanCalculator $calculator,
        private readonly AuditLogger $audit,
    ) {}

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
     * Kredit yang angsurannya sudah dibayar tidak dapat dibatalkan lewat void/retur; pengembaliannya diselesaikan
     * di luar sistem. Panggil setelah baris kredit dikunci.
     */
    public function assertCancellable(StoreCredit $credit): void
    {
        if ($credit->status !== StoreCreditStatus::Active || $credit->payments()->exists()) {
            throw new BusinessException(
                ErrorCode::StoreCreditHasPayments,
                "Kredit {$credit->number} sudah ada angsuran yang dibayar; penjualan ini tidak dapat di-void atau diretur.",
                409,
            );
        }
    }

    /**
     * Membatalkan kredit penjualan yang di-void atau diretur. Sisa angsuran tidak lagi ditagih.
     */
    public function cancelForReversal(StoreCredit $credit, SaleReversal $reversal): void
    {
        $this->assertCancellable($credit);

        $credit->update([
            'status' => StoreCreditStatus::Cancelled,
            'sale_reversal_id' => $reversal->id,
            'cancelled_at' => now(),
        ]);
    }

    /**
     * Admin menerima angsuran tunai: angsuran belum dibayar yang paling lama. Pengulangan dengan Idempotency-Key yang
     * sama mengembalikan pembayaran yang sama.
     *
     * @return array{0: StoreCreditPayment, 1: bool} pembayaran dan apakah ini hasil pengulangan
     */
    public function payInstallment(StoreCredit $credit, User $admin, string $idempotencyKey): array
    {
        $existing = $this->findPayment($credit, $admin, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        return DB::transaction(function () use ($credit, $admin, $idempotencyKey) {
            /** @var StoreCredit $locked */
            $locked = StoreCredit::query()->with('installments')->whereKey($credit->id)->lockForUpdate()->firstOrFail();

            $existing = $this->findPayment($locked, $admin, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            if ($locked->status !== StoreCreditStatus::Active) {
                throw new BusinessException(ErrorCode::StoreCreditInvalidStatus, 'Kredit ini tidak sedang berjalan.', 409);
            }

            /** @var StoreCreditInstallment $next */
            $next = $locked->installments->first(fn (StoreCreditInstallment $installment) => $installment->paid_at === null);
            $payment = $this->recordPayment($locked, StoreCreditPaymentType::CashInstallment, [$next], "Angsuran ke-{$next->number} ({$next->period}) tunai di kantor koperasi", $admin, $idempotencyKey);

            $this->audit->record('store_credit.installment_paid', $locked, null, [
                'installment' => $next->number,
                'period' => $next->period,
                'amount' => $payment->total(),
                'store_credit_payment_id' => $payment->id,
                'status' => $locked->status->value,
            ]);

            return [$payment, false];
        });
    }

    /**
     * Mencatat pembayaran angsuran: baris ledger baru, angsuran ditandai dibayar, dan kredit lunas bila seluruh
     * pokok sudah dibayar. Kredit harus sudah dikunci dan masih berjalan.
     *
     * @param  list<StoreCreditInstallment>  $installments
     */
    public function recordPayment(
        StoreCredit $credit,
        StoreCreditPaymentType $type,
        array $installments,
        string $description,
        ?User $actor = null,
        ?string $idempotencyKey = null,
        ?SavingsLoanPosting $posting = null,
    ): StoreCreditPayment {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Pembayaran kredit belanja harus di dalam transaksi database.');
        }

        $principal = array_sum(array_map(fn (StoreCreditInstallment $installment) => $installment->principal, $installments));
        $service = array_sum(array_map(fn (StoreCreditInstallment $installment) => $installment->service, $installments));
        if ($installments === [] || $credit->status !== StoreCreditStatus::Active || $credit->principal_paid + $principal > $credit->amount) {
            throw new LogicException("Pembayaran kredit {$credit->number} tidak sah.");
        }

        $payment = StoreCreditPayment::create([
            'store_credit_id' => $credit->id,
            'type' => $type,
            'principal' => $principal,
            'service' => $service,
            'description' => mb_substr($description, 0, 255),
            'idempotency_key' => $idempotencyKey,
            'user_id' => $actor !== null ? $actor->id : (is_int(Auth::id()) ? Auth::id() : null),
            'savings_loan_posting_id' => $posting?->id,
        ]);

        $now = now();
        StoreCreditInstallment::query()
            ->whereKey(array_map(fn (StoreCreditInstallment $installment) => $installment->id, $installments))
            ->whereNull('paid_at')
            ->update(['paid_at' => $now, 'store_credit_payment_id' => $payment->id]);

        $principalPaid = $credit->principal_paid + $principal;
        $paidOff = $principalPaid === $credit->amount;
        $credit->update([
            'principal_paid' => $principalPaid,
            'status' => $paidOff ? StoreCreditStatus::PaidOff : $credit->status,
            'paid_off_at' => $paidOff ? $now : null,
        ]);
        $credit->load('installments');

        return $payment;
    }

    private function findPayment(StoreCredit $credit, User $admin, string $idempotencyKey): ?StoreCreditPayment
    {
        $payment = StoreCreditPayment::query()->where('user_id', $admin->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($payment !== null && ($payment->store_credit_id !== $credit->id || $payment->type !== StoreCreditPaymentType::CashInstallment)) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk pembayaran lain.', 422);
        }

        return $payment;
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
