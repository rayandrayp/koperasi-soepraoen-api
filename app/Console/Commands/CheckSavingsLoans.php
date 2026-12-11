<?php

namespace App\Console\Commands;

use App\Services\SavingsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('savings-loan:check')]
#[Description('Membandingkan cache simpanan dan pinjaman dengan ledger-nya (hanya membaca).')]
class CheckSavingsLoans extends Command
{
    public function handle(SavingsService $savings): int
    {
        $result = $savings->reconcile();
        $ok = true;

        if ($result['mismatched_accounts'] === [] && $result['difference'] === 0) {
            $this->info("Simpanan semua rekening cocok dengan ledger ({$result['account_count']} rekening, total Rp {$result['total_balance']}).");
        } else {
            $ok = false;
            $this->error(count($result['mismatched_accounts']).' saldo simpanan tidak cocok dengan ledger:');
            $this->table(['Rekening', 'Anggota', 'Jenis', 'Saldo (cache)', 'Jumlah mutasi'], $result['mismatched_accounts']);
        }

        // Terbayar (cache) = jumlah loan_payments, dan pokok angsuran lunas = pokok terbayar.
        $payments = DB::table('loan_payments')->selectRaw('loan_id, SUM(principal) AS principal, SUM(interest) AS interest')->groupBy('loan_id');
        $paidInstallments = DB::table('loan_installments')->whereNotNull('paid_at')->selectRaw('loan_id, SUM(principal) AS principal')->groupBy('loan_id');
        $loans = DB::table('loans')
            ->leftJoinSub($payments, 'p', 'p.loan_id', '=', 'loans.id')
            ->leftJoinSub($paidInstallments, 'i', 'i.loan_id', '=', 'loans.id')
            ->selectRaw('loans.number, loans.principal_paid, loans.interest_paid, COALESCE(p.principal, 0) AS ledger_principal, COALESCE(p.interest, 0) AS ledger_interest, COALESCE(i.principal, 0) AS installment_principal')
            ->whereRaw('loans.principal_paid <> COALESCE(p.principal, 0) OR loans.interest_paid <> COALESCE(p.interest, 0) OR loans.principal_paid <> COALESCE(i.principal, 0)')
            ->orderBy('loans.id')
            ->get();

        if ($loans->isEmpty()) {
            $this->info('Pembayaran semua pinjaman cocok dengan ledger.');
        } else {
            $ok = false;
            $this->error($loans->count().' pinjaman tidak cocok dengan ledger pembayaran:');
            $this->table(['Pinjaman', 'Pokok (cache)', 'Bunga (cache)', 'Pokok (ledger)', 'Bunga (ledger)', 'Pokok angsuran lunas'], $loans->map(fn (object $row) => (array) $row)->all());
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
