<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanInstallment;
use Carbon\CarbonImmutable;

/**
 * Rumus simpan pinjam. Angkanya dari config('koperasi.savings_loan') dan boleh berubah;
 * pinjaman yang sudah ada memakai bunga yang disalin saat pengajuan.
 *
 * - Bunga flat per bulan = pokok pinjaman × bunga (basis poin), dibulatkan ke rupiah terdekat.
 * - Pokok per bulan dibulatkan ke atas ke `principal_rounding`; selisihnya masuk angsuran terakhir.
 *
 * @phpstan-type Simulation array{principal: int, interest: int, monthly: int, last_principal: int, total_interest: int, total_payment: int, admin_fee: int, net_disbursed: int}
 * @phpstan-type PayoffQuote array{principal: int, interest: int, total: int, waived_interest: int, installment_count: int}
 */
class LoanCalculator
{
    public static function currentPeriod(): string
    {
        return now((string) config('koperasi.timezone'))->format('Y-m');
    }

    public static function addMonths(string $period, int $months): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)?->addMonthsNoOverflow($months)->format('Y-m') ?? $period;
    }

    /**
     * Nilai persen (basis poin) dari suatu nominal, dibulatkan setengah ke atas.
     */
    public static function percentOf(int $amount, int $basisPoints): int
    {
        return intdiv($amount * $basisPoints + 5000, 10000);
    }

    public function interestRateBp(): int
    {
        return (int) config('koperasi.savings_loan.interest_rate_bp');
    }

    public function adminFee(int $amount): int
    {
        return self::percentOf($amount, (int) config('koperasi.savings_loan.admin_fee_bp'));
    }

    /**
     * @return list<int>
     */
    public function tenors(): array
    {
        return array_values(array_filter((array) config('koperasi.savings_loan.tenors'), fn ($tenor) => is_int($tenor) && $tenor > 0));
    }

    public function minAmount(): int
    {
        return (int) config('koperasi.savings_loan.min_amount');
    }

    /**
     * Plafon setiap anggota aktif, berapa pun simpanannya (AR-18); tidak kurang dari pinjaman minimum.
     */
    public function plafonBase(): int
    {
        return max($this->minAmount(), (int) config('koperasi.savings_loan.plafon_base'));
    }

    /**
     * Plafon = min(plafon_max, max(plafon_base, total simpanan × plafon_multiplier dibulatkan ke bawah ke plafon_rounding)).
     */
    public function plafon(int $totalSavings): int
    {
        $rounding = max(1, (int) config('koperasi.savings_loan.plafon_rounding'));
        $fromSavings = intdiv($totalSavings * (int) config('koperasi.savings_loan.plafon_multiplier'), $rounding) * $rounding;

        return min((int) config('koperasi.savings_loan.plafon_max'), max($this->plafonBase(), $fromSavings));
    }

    /**
     * Membagi pokok ke beberapa angsuran: dibulatkan ke atas, selisih di angsuran terakhir.
     * Null bila pembulatan membuat angsuran terakhir nol atau negatif.
     *
     * @return list<int>|null
     */
    public function splitPrincipal(int $total, int $count): ?array
    {
        if ($count < 1) {
            return null;
        }

        $rounding = max(1, (int) config('koperasi.savings_loan.principal_rounding'));
        $per = intdiv($total + $count * $rounding - 1, $count * $rounding) * $rounding;
        $last = $total - $per * ($count - 1);

        if ($last <= 0) {
            return null;
        }

        return [...array_fill(0, $count - 1, $per), $last];
    }

    /**
     * Rincian pinjaman sebelum diajukan.
     *
     * @return Simulation|null null bila nominal dan tenor tidak dapat dibagi (lihat splitPrincipal)
     */
    public function simulate(int $amount, int $tenor, ?int $rateBp = null): ?array
    {
        $principals = $this->splitPrincipal($amount, $tenor);
        if ($principals === null) {
            return null;
        }

        $interest = self::percentOf($amount, $rateBp ?? $this->interestRateBp());
        $adminFee = $this->adminFee($amount);

        return [
            'principal' => $principals[0],
            'interest' => $interest,
            'monthly' => $principals[0] + $interest,
            'last_principal' => $principals[$tenor - 1],
            'total_interest' => $interest * $tenor,
            'total_payment' => $amount + $interest * $tenor,
            'admin_fee' => $adminFee,
            'net_disbursed' => $amount - $adminFee,
        ];
    }

    /**
     * Angsuran per bulan (angsuran pertama). Dari jadwal bila sudah ada; sebelum disetujui (atau bila ditolak):
     * perkiraan dengan rumus yang sama saat persetujuan, memakai bunga yang disalin saat pengajuan (AR-16).
     * Perkiraan bisa berbeda bila aturan pembulatan pokok diubah sebelum pinjaman disetujui.
     */
    public function monthlyInstallment(Loan $loan): int
    {
        /** @var LoanInstallment|null $first */
        $first = $loan->installments->first();
        if ($first !== null) {
            return $first->total();
        }

        $principals = $this->splitPrincipal($loan->amount, $loan->tenor);

        return $principals === null ? 0 : $principals[0] + self::percentOf($loan->amount, $loan->interest_rate_bp);
    }

    /**
     * Jadwal angsuran mulai $firstPeriod.
     *
     * @param  list<int>  $principals
     * @return list<array{number: int, period: string, principal: int, interest: int}>
     */
    public function schedule(array $principals, int $interest, string $firstPeriod): array
    {
        $rows = [];
        foreach ($principals as $index => $principal) {
            $rows[] = [
                'number' => $index + 1,
                'period' => self::addMonths($firstPeriod, $index),
                'principal' => $principal,
                'interest' => $interest,
            ];
        }

        return $rows;
    }

    /**
     * Angsuran menunggak: belum dibayar, dan periodenya sudah lewat atau sudah diposting (gagal potong).
     *
     * @return list<LoanInstallment>
     */
    public function overdue(Loan $loan, ?string $cutoff = null): array
    {
        $current = $cutoff ?? SavingsLoanPeriods::overdueCutoff();

        return array_values($loan->installments->filter(fn (LoanInstallment $installment) => $installment->paid_at === null && $installment->period < $current)->all());
    }

    /**
     * Pelunasan dipercepat: sisa pokok + bunga angsuran menunggak + bunga sejumlah
     * `early_payoff_interest_months` angsuran berikutnya (mulai periode pertama yang belum menunggak).
     *
     * @return PayoffQuote
     */
    public function payoffQuote(Loan $loan, ?string $cutoff = null): array
    {
        $current = $cutoff ?? SavingsLoanPeriods::overdueCutoff();
        $unpaid = $loan->installments->filter(fn (LoanInstallment $installment) => $installment->paid_at === null)->values();
        $chargedAhead = max(0, (int) config('koperasi.savings_loan.early_payoff_interest_months'));

        $principal = 0;
        $interest = 0;
        $scheduledInterest = 0;
        foreach ($unpaid as $installment) {
            $principal += $installment->principal;
            $scheduledInterest += $installment->interest;

            if ($installment->period < $current) {
                $interest += $installment->interest;
            } elseif ($chargedAhead > 0) {
                $interest += $installment->interest;
                $chargedAhead--;
            }
        }

        return [
            'principal' => $principal,
            'interest' => $interest,
            'total' => $principal + $interest,
            'waived_interest' => $scheduledInterest - $interest,
            'installment_count' => $unpaid->count(),
        ];
    }
}
