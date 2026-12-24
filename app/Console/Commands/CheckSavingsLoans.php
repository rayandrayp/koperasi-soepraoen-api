<?php

namespace App\Console\Commands;

use App\Services\SavingsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('savings-loan:check')]
#[Description('Membandingkan cache simpanan, pinjaman, dan kredit belanja dengan ledger-nya (hanya membaca).')]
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

        // Terbayar (cache) = jumlah pembayaran di ledger, dan pokok angsuran lunas = pokok terbayar.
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

        $creditPayments = DB::table('store_credit_payments')->selectRaw('store_credit_id, SUM(principal) AS principal, SUM(service) AS service')->groupBy('store_credit_id');
        $paidCredits = DB::table('store_credit_installments')->whereNotNull('paid_at')->selectRaw('store_credit_id, SUM(principal) AS principal, SUM(service) AS service')->groupBy('store_credit_id');
        $credits = DB::table('store_credits')
            ->leftJoinSub($creditPayments, 'p', 'p.store_credit_id', '=', 'store_credits.id')
            ->leftJoinSub($paidCredits, 'i', 'i.store_credit_id', '=', 'store_credits.id')
            ->selectRaw('store_credits.number, store_credits.principal_paid, COALESCE(p.principal, 0) AS ledger_principal, COALESCE(p.service, 0) AS ledger_service, COALESCE(i.principal, 0) AS installment_principal, COALESCE(i.service, 0) AS installment_service')
            ->whereRaw('store_credits.principal_paid <> COALESCE(p.principal, 0) OR COALESCE(p.principal, 0) <> COALESCE(i.principal, 0) OR COALESCE(p.service, 0) <> COALESCE(i.service, 0)')
            ->orderBy('store_credits.id')
            ->get();

        if ($credits->isEmpty()) {
            $this->info('Pembayaran semua kredit belanja cocok dengan ledger.');
        } else {
            $ok = false;
            $this->error($credits->count().' kredit belanja tidak cocok dengan ledger pembayaran:');
            $this->table(['Kredit', 'Pokok (cache)', 'Pokok (ledger)', 'Jasa (ledger)', 'Pokok angsuran lunas', 'Jasa angsuran lunas'], $credits->map(fn (object $row) => (array) $row)->all());
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
