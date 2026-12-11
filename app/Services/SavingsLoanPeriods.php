<?php

namespace App\Services;

use App\Enums\SavingsLoanPostingStatus;
use App\Models\SavingsLoanPosting;

/**
 * Periode potong gaji simpan pinjam. Posting berurutan mulai `posting_start_period`, paling jauh
 * sampai bulan berjalan; periode yang sudah diposting terkunci.
 */
class SavingsLoanPeriods
{
    public static function lastPosted(): ?string
    {
        $period = SavingsLoanPosting::query()->max('posted_period');

        return is_string($period) ? $period : null;
    }

    /**
     * Periode yang harus diposting berikutnya.
     */
    public static function next(): string
    {
        $last = self::lastPosted();
        if ($last !== null) {
            return LoanCalculator::addMonths($last, 1);
        }

        $start = config('koperasi.savings_loan.posting_start_period');

        return is_string($start) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $start) === 1 ? $start : LoanCalculator::currentPeriod();
    }

    /**
     * Angsuran belum dibayar dengan periode sebelum ini adalah tunggakan: periodenya sudah lewat,
     * atau periodenya sudah diposting (gagal potong).
     */
    public static function overdueCutoff(): string
    {
        $current = LoanCalculator::currentPeriod();
        $last = self::lastPosted();

        return $last !== null && $last >= $current ? LoanCalculator::addMonths($last, 1) : $current;
    }

    /**
     * Periode angsuran pertama pinjaman yang baru dicairkan: mulai bulan berjalan, melewati periode
     * yang daftar potongannya sudah dibuat atau diposting (sudah dikirim ke bagian keuangan).
     */
    public static function firstInstallment(): string
    {
        $period = LoanCalculator::currentPeriod();
        $taken = SavingsLoanPosting::query()
            ->where('period', '>=', $period)
            ->where('status', '!=', SavingsLoanPostingStatus::Cancelled->value)
            ->distinct()
            ->pluck('period')
            ->all();

        while (in_array($period, $taken, true)) {
            $period = LoanCalculator::addMonths($period, 1);
        }

        return $period;
    }
}
