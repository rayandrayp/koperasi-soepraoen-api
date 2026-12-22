<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kredit belanja lama dari PUSKOPAD (KB3): kredit hasil impor tidak punya penjualan di sistem ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_credits', function (Blueprint $table) {
            $table->foreignId('sale_id')->nullable()->change();
            $table->foreignId('import_batch_id')->nullable()->after('sale_reversal_id')->constrained()->restrictOnDelete();
            $table->string('legacy_number', 50)->nullable()->unique()->after('import_batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('store_credits', function (Blueprint $table) {
            $table->dropUnique(['legacy_number']);
            $table->dropColumn('legacy_number');
            $table->dropConstrainedForeignId('import_batch_id');
            $table->foreignId('sale_id')->nullable(false)->change();
        });
    }
};
