<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('stock:check')]
#[Description('Membandingkan cache stok produk dengan jumlah mutasi stok (hanya membaca).')]
class CheckStock extends Command
{
    public function handle(): int
    {
        $totals = DB::table('stock_movements')
            ->selectRaw('product_id, SUM(quantity) AS total')
            ->groupBy('product_id');

        $mismatches = DB::table('products')
            ->leftJoinSub($totals, 'ledger', 'ledger.product_id', '=', 'products.id')
            ->selectRaw('products.id, products.sku, products.name, products.stock_on_hand, COALESCE(ledger.total, 0) AS ledger_total')
            ->whereRaw('products.stock_on_hand <> COALESCE(ledger.total, 0)')
            ->orderBy('products.id')
            ->get();

        if ($mismatches->isEmpty()) {
            $this->info('Stok semua produk cocok dengan jumlah mutasi ('.DB::table('products')->count().' produk).');

            return self::SUCCESS;
        }

        $this->error("{$mismatches->count()} produk tidak cocok dengan jumlah mutasi:");
        $this->table(
            ['ID', 'SKU', 'Nama', 'Stok (cache)', 'Jumlah mutasi'],
            $mismatches->map(fn (object $row) => (array) $row)->all(),
        );

        return self::FAILURE;
    }
}
