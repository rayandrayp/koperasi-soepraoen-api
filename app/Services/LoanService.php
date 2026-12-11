<?php

namespace App\Services;

use App\Enums\DisbursementMethod;
use App\Enums\ErrorCode;
use App\Enums\LoanPaymentType;
use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\User;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Pinjaman anggota: pengajuan, persetujuan + pencairan (dicatat), angsuran tunai, dan pelunasan dipercepat.
 * Pinjaman tidak pernah menyentuh saldo belanja (wallets).
 *
 * @phpstan-type Eligibility array{eligible: bool, code: string|null, reason: string|null, plafon: int}
 */
class LoanService
{
    public const NUMBER_PREFIX = 'PJM';

    public function __construct(
        private readonly LoanCalculator $calculator,
        private readonly NumberSequence $sequence,
        private readonly AuditLogger $audit,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * Apakah anggota boleh mengajukan pinjaman baru, dan bila tidak, alasannya.
     *
     * @return Eligibility
     */
    public function eligibility(Member $member, ?SavingsAccount $account = null): array
    {
        $plafon = $this->calculator->plafon(($account ?? $member->savingsAccount)->total());
        $deny = fn (string $reason) => ['eligible' => false, 'code' => ErrorCode::LoanNotEligible->value, 'reason' => $reason, 'plafon' => $plafon];

        if ($member->status !== MemberStatus::Active) {
            return $deny('Hanya anggota aktif yang dapat mengajukan pinjaman.');
        }

        $open = Loan::query()->where('member_id', $member->id)->whereIn('status', [LoanStatus::Submitted, LoanStatus::Active])->first();
        if ($open !== null) {
            return $deny($open->status === LoanStatus::Submitted
                ? 'Masih ada pengajuan yang menunggu persetujuan pengurus.'
                : 'Masih ada pinjaman berjalan. Pinjaman baru dapat diajukan setelah lunas.');
        }

        if ($plafon < $this->calculator->minAmount()) {
            return $deny('Total simpanan belum mencukupi untuk mengajukan pinjaman.');
        }

        return ['eligible' => true, 'code' => null, 'reason' => null, 'plafon' => $plafon];
    }

    /**
     * Pengajuan pinjaman oleh anggota. Bunga dan biaya admin disalin dari aturan saat ini.
     *
     * @return array{0: Loan, 1: bool} pinjaman dan apakah ini hasil pengulangan
     */
    public function apply(Member $member, int $amount, int $tenor, string $purpose, string $idempotencyKey): array
    {
        $existing = $this->findApplication($member, $amount, $tenor, $purpose, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        $sequence = $this->sequence->monthly(self::NUMBER_PREFIX);

        return DB::transaction(function () use ($member, $amount, $tenor, $purpose, $idempotencyKey, $sequence) {
            // Kunci rekening simpanan: pengajuan bersamaan dari anggota yang sama berjalan bergiliran.
            /** @var SavingsAccount $account */
            $account = SavingsAccount::query()->where('member_id', $member->id)->lockForUpdate()->firstOrFail();

            $existing = $this->findApplication($member, $amount, $tenor, $purpose, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            $eligibility = $this->eligibility($member, $account);
            if (! $eligibility['eligible']) {
                throw new BusinessException(ErrorCode::LoanNotEligible, (string) $eligibility['reason'], 422);
            }

            if (! in_array($tenor, $this->calculator->tenors(), true)) {
                $this->invalid('tenor', 'Jangka waktu tidak tersedia.');
            }

            if ($amount < $this->calculator->minAmount() || $amount > $eligibility['plafon']) {
                $this->invalid('amount', sprintf('Nominal harus antara Rp %s dan plafon Rp %s.', self::rupiah($this->calculator->minAmount()), self::rupiah($eligibility['plafon'])));
            }

            if ($this->calculator->simulate($amount, $tenor) === null) {
                $this->invalid('amount', 'Nominal terlalu kecil untuk jangka waktu ini.');
            }

            $loan = Loan::create([
                'number' => sprintf('%s-%03d', $sequence, $this->sequence->next($sequence)),
                'member_id' => $member->id,
                'amount' => $amount,
                'tenor' => $tenor,
                'interest_rate_bp' => $this->calculator->interestRateBp(),
                'admin_fee' => $this->calculator->adminFee($amount),
                'purpose' => $purpose,
                'status' => LoanStatus::Submitted,
                'submitted_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);

            return [$loan, false];
        });
    }

    /**
     * Setujui dan cairkan. Pencairan hanya dicatat (metode + referensi); jadwal angsuran
     * dimulai periode berjalan, atau sesudahnya bila daftar potongan periode itu sudah dibuat.
     */
    public function approve(Loan $loan, DisbursementMethod $method, ?string $reference, User $admin): Loan
    {
        return DB::transaction(function () use ($loan, $method, $reference, $admin) {
            $locked = $this->lockLoan($loan, LoanStatus::Submitted);
            $member = $locked->member;

            if ($member->status !== MemberStatus::Active) {
                throw new BusinessException(ErrorCode::MemberInactive, 'Anggota tidak aktif; pinjaman tidak dapat dicairkan.', 403);
            }

            $principals = $this->calculator->splitPrincipal($locked->amount, $locked->tenor);
            if ($principals === null) {
                throw new LogicException("Pinjaman {$locked->number} tidak dapat dijadwalkan.");
            }

            $locked->update([
                'status' => LoanStatus::Active,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'disbursement_method' => $method,
                'disbursement_reference' => $reference,
                'disbursed_at' => now(),
            ]);

            $interest = LoanCalculator::percentOf($locked->amount, $locked->interest_rate_bp);
            $locked->installments()->createMany($this->calculator->schedule($principals, $interest, SavingsLoanPeriods::firstInstallment()));

            $this->audit->record('loan.approved', $locked, ['status' => LoanStatus::Submitted->value], [
                'status' => LoanStatus::Active->value,
                'amount' => $locked->amount,
                'net_disbursed' => $locked->amount - $locked->admin_fee,
                'disbursement_method' => $method->value,
                'disbursement_reference' => $reference,
            ]);

            return $locked->refresh();
        });
    }

    public function reject(Loan $loan, string $reason, User $admin): Loan
    {
        return DB::transaction(function () use ($loan, $reason, $admin) {
            $locked = $this->lockLoan($loan, LoanStatus::Submitted);
            $locked->update([
                'status' => LoanStatus::Rejected,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'reject_reason' => $reason,
            ]);

            $this->audit->record('loan.rejected', $locked, ['status' => LoanStatus::Submitted->value], [
                'status' => LoanStatus::Rejected->value,
                'reason' => $reason,
            ]);

            return $locked;
        });
    }

    /**
     * Bayar tunai angsuran tertua yang belum lunas, di kantor koperasi.
     *
     * @return array{0: LoanPayment, 1: bool} pembayaran dan apakah ini hasil pengulangan
     */
    public function payInstallment(Loan $loan, User $admin, string $idempotencyKey): array
    {
        $existing = $this->findPayment($loan, LoanPaymentType::CashInstallment, $admin, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        return DB::transaction(function () use ($loan, $admin, $idempotencyKey) {
            $locked = $this->lockLoan($loan, LoanStatus::Active);

            $existing = $this->findPayment($locked, LoanPaymentType::CashInstallment, $admin, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            /** @var LoanInstallment $next */
            $next = $locked->installments->first(fn (LoanInstallment $installment) => $installment->paid_at === null);

            $payment = $this->recordPayment(
                $locked,
                LoanPaymentType::CashInstallment,
                [$next],
                $next->principal,
                $next->interest,
                "Angsuran ke-{$next->number} ({$next->period}) tunai di kantor koperasi",
                $idempotencyKey,
                $admin,
            );

            $this->audit->record('loan.installment_paid', $locked, null, [
                'installment' => $next->number,
                'period' => $next->period,
                'amount' => $payment->total(),
                'loan_payment_id' => $payment->id,
                'status' => $locked->status->value,
            ]);

            return [$payment, false];
        });
    }

    /**
     * Pelunasan dipercepat. $expectedTotal adalah nominal yang ditampilkan ke admin (dari
     * payoff-quote); bila berbeda dengan hitungan server saat ini, pelunasan ditolak.
     *
     * @return array{0: LoanPayment, 1: bool} pembayaran dan apakah ini hasil pengulangan
     */
    public function payoff(Loan $loan, int $expectedTotal, User $admin, string $idempotencyKey): array
    {
        $existing = $this->findPayment($loan, LoanPaymentType::EarlyPayoff, $admin, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        return DB::transaction(function () use ($loan, $expectedTotal, $admin, $idempotencyKey) {
            $locked = $this->lockLoan($loan, LoanStatus::Active);

            $existing = $this->findPayment($locked, LoanPaymentType::EarlyPayoff, $admin, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            $quote = $this->calculator->payoffQuote($locked);
            if ($quote['total'] !== $expectedTotal) {
                throw new BusinessException(ErrorCode::PaymentTotalMismatch, sprintf('Nominal pelunasan saat ini Rp %s; muat ulang rincian pelunasan.', self::rupiah($quote['total'])), 409);
            }

            $unpaid = array_values($locked->installments->filter(fn (LoanInstallment $installment) => $installment->paid_at === null)->all());
            $payment = $this->recordPayment(
                $locked,
                LoanPaymentType::EarlyPayoff,
                $unpaid,
                $quote['principal'],
                $quote['interest'],
                sprintf('Pelunasan dipercepat (%d angsuran, bunga tidak ditagih Rp %s)', $quote['installment_count'], self::rupiah($quote['waived_interest'])),
                $idempotencyKey,
                $admin,
            );

            $this->audit->record('loan.paid_off_early', $locked, null, [
                'principal' => $quote['principal'],
                'interest' => $quote['interest'],
                'waived_interest' => $quote['waived_interest'],
                'installments' => $quote['installment_count'],
                'loan_payment_id' => $payment->id,
            ]);

            return [$payment, false];
        });
    }

    /**
     * Menulis baris loan_payments, menandai angsuran lunas, dan memperbarui cache pinjaman.
     * Dipanggil di dalam transaksi dengan pinjaman yang sudah dikunci. Pelaku = $actor, atau pengguna yang sedang masuk.
     *
     * @param  list<LoanInstallment>  $installments
     */
    public function recordPayment(Loan $loan, LoanPaymentType $type, array $installments, int $principal, int $interest, string $description, ?string $idempotencyKey = null, ?User $actor = null): LoanPayment
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Pembayaran pinjaman harus di dalam transaksi database.');
        }

        if ($installments === [] || $loan->principal_paid + $principal > $loan->amount) {
            throw new LogicException("Pembayaran pinjaman {$loan->number} tidak sah.");
        }

        $actorId = $actor !== null ? $actor->id : $this->auth->guard()->id();
        $payment = LoanPayment::create([
            'loan_id' => $loan->id,
            'type' => $type,
            'principal' => $principal,
            'interest' => $interest,
            'description' => $description,
            'idempotency_key' => $idempotencyKey,
            'user_id' => is_int($actorId) ? $actorId : null,
        ]);

        $now = now();
        LoanInstallment::query()
            ->whereKey(array_map(fn (LoanInstallment $installment) => $installment->id, $installments))
            ->whereNull('paid_at')
            ->update(['paid_at' => $now, 'loan_payment_id' => $payment->id]);

        $principalPaid = $loan->principal_paid + $principal;
        $paidOff = $principalPaid === $loan->amount;
        $loan->update([
            'principal_paid' => $principalPaid,
            'interest_paid' => $loan->interest_paid + $interest,
            'status' => $paidOff ? LoanStatus::PaidOff : $loan->status,
            'paid_off_at' => $paidOff ? $now : null,
        ]);
        $loan->load('installments');

        return $payment;
    }

    private function lockLoan(Loan $loan, LoanStatus $expected): Loan
    {
        /** @var Loan $locked */
        $locked = Loan::query()->with(['member', 'installments'])->whereKey($loan->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== $expected) {
            throw new BusinessException(ErrorCode::LoanInvalidStatus, match ($expected) {
                LoanStatus::Submitted => 'Pengajuan ini sudah diputuskan.',
                default => 'Pinjaman ini tidak sedang berjalan.',
            }, 409);
        }

        return $locked;
    }

    private function findApplication(Member $member, int $amount, int $tenor, string $purpose, string $idempotencyKey): ?Loan
    {
        $loan = Loan::query()->where('member_id', $member->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($loan !== null && ($loan->amount !== $amount || $loan->tenor !== $tenor || $loan->purpose !== $purpose)) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk pengajuan lain.', 422);
        }

        return $loan;
    }

    private function findPayment(Loan $loan, LoanPaymentType $type, User $admin, string $idempotencyKey): ?LoanPayment
    {
        $payment = LoanPayment::query()->where('user_id', $admin->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($payment !== null && ($payment->loan_id !== $loan->id || $payment->type !== $type)) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk pembayaran lain.', 422);
        }

        return $payment;
    }

    private function invalid(string $field, string $message): never
    {
        throw new BusinessException(ErrorCode::ValidationFailed, $message, 422, [$field => [$message]]);
    }

    private static function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
