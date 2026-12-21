<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot HPP (harga beli) dan HPJ (harga jual) saat hitungan opname diisi, untuk nilai selisih di Laporan Riwayat
 * Stok Opname (E2). Baris lama diisi harga produk saat migrasi (lihat docs/ASUMSI.md, E2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocktake_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_cost')->default(0)->after('difference');
            $table->unsignedBigInteger('unit_price')->default(0)->after('unit_cost');
        });

        DB::table('stocktake_items')
            ->join('products', 'products.id', '=', 'stocktake_items.product_id')
            ->update([
                'stocktake_items.unit_cost' => DB::raw('products.purchase_price'),
                'stocktake_items.unit_price' => DB::raw('products.selling_price'),
            ]);
    }

    public function down(): void
    {
        Schema::table('stocktake_items', function (Blueprint $table) {
            $table->dropColumn(['unit_cost', 'unit_price']);
        });
    }
};
