<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dokumen penyesuaian stok; mutasinya ada di stock_movements (type adjustment).
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->integer('quantity');
            $table->string('reason', 20);
            $table->string('note', 255);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE stock_adjustments ADD CONSTRAINT stock_adjustments_quantity_check CHECK (quantity <> 0)');

        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->string('status', 20);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        DB::statement("ALTER TABLE stocktakes ADD CONSTRAINT stocktakes_status_check CHECK (status IN ('draft', 'confirmed', 'cancelled'))");

        Schema::create('stocktake_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            // Stok sistem saat hitungan diisi; selisih diterapkan sebagai delta saat konfirmasi.
            $table->integer('system_quantity');
            $table->integer('counted_quantity');
            $table->integer('difference');
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('counted_at');

            $table->unique(['stocktake_id', 'product_id']);
        });

        DB::statement('ALTER TABLE stocktake_items ADD CONSTRAINT stocktake_items_difference_check CHECK (counted_quantity >= 0 AND difference = counted_quantity - system_quantity)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_items');
        Schema::dropIfExists('stocktakes');
        Schema::dropIfExists('stock_adjustments');
    }
};
