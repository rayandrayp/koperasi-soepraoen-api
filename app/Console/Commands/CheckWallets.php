<?php

namespace App\Console\Commands;

use App\Http\Support\LocalDate;
use App\Services\WalletService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('wallet:check')]
#[Description('Membandingkan cache saldo anggota dengan jumlah mutasi saldo (hanya membaca).')]
class CheckWallets extends Command
{
    public function handle(WalletService $wallets): int
    {
        $result = $wallets->reconcile(LocalDate::today());

        if ($result['mismatched_wallets'] === [] && $result['difference'] === 0) {
            $this->info("Saldo semua dompet cocok dengan ledger ({$result['wallet_count']} dompet, total Rp {$result['total_balance']}).");

            return self::SUCCESS;
        }

        $this->error(count($result['mismatched_wallets']).' dompet tidak cocok dengan ledger:');
        $this->table(['Dompet', 'Anggota', 'Saldo (cache)', 'Jumlah mutasi'], $result['mismatched_wallets']);

        return self::FAILURE;
    }
}
