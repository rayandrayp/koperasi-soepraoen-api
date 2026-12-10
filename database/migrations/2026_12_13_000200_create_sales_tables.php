<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('cash_shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source', 10)->default('kasir');
            $table->string('status', 15)->default('completed');
            $table->unsignedBigInteger('subtotal');
            $table->string('discount_type', 10)->nullable();
            $table->unsignedBigInteger('discount_value')->nullable();
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('total');
            $table->foreignId('discount_authorized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->timestamp('completed_at');
            $table->timestamps();

            $table->unique(['cashier_id', 'idempotency_key']);
            $table->index(['cash_shift_id', 'status']);
            $table->index('completed_at');
        });

        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_status_check CHECK (status IN ('completed', 'voided', 'returned'))");
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_total_check CHECK (discount_amount <= subtotal AND total = subtotal - discount_amount)');

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            // Snapshot saat transaksi: perubahan produk sesudahnya tidak mengubah struk.
            $table->string('sku', 50);
            $table->string('name');
            $table->string('unit_name', 50);
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('unit_cost');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('discount_amount');
            $table->unsignedBigInteger('total');

            $table->unique(['sale_id', 'product_id']);
        });

        DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_subtotal_check CHECK (subtotal = quantity * unit_price)');
        DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_total_check CHECK (discount_amount <= subtotal AND total = subtotal - discount_amount)');

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->string('method', 10);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('cash_received')->nullable();
            $table->unsignedBigInteger('change_amount')->nullable();
            $table->string('reference', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['sale_id', 'method']);
        });

        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_method_check CHECK (method IN ('cash', 'wallet', 'qris'))");
        DB::statement('ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_cash_check CHECK (method <> 'cash' OR (cash_received >= amount AND change_amount = cash_received - amount))");

        Schema::create('sale_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->unique()->constrained()->restrictOnDelete();
            $table->string('type', 10);
            $table->string('reason', 500);
            // Shift yang mengeluarkan uang: shift penjualan (void) atau shift pemroses (retur).
            $table->foreignId('cash_shift_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('cash_refunded');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->timestamp('created_at')->useCurrent();

            $table->index('cash_shift_id');
        });

        DB::statement("ALTER TABLE sale_reversals ADD CONSTRAINT sale_reversals_type_check CHECK (type IN ('void', 'return'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_reversals');
        Schema::dropIfExists('sale_payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
