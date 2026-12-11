<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->unique();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->string('payment_method', 15);
            $table->string('status', 20);
            $table->unsignedBigInteger('total');
            $table->char('pickup_code', 4);
            // Batas menunggu pembayaran; reservasi `pending_payment` tidak aktif lagi setelah lewat.
            $table->timestamp('reservation_expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->unsignedBigInteger('wallet_refunded')->default(0);
            // Pengembalian QRIS secara tunai dari kas shift pembatal.
            $table->unsignedBigInteger('qris_refunded_cash')->default(0);
            $table->foreignId('refund_cash_shift_id')->nullable()->constrained('cash_shifts')->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->timestamps();

            $table->unique(['member_id', 'idempotency_key']);
            $table->index(['status', 'reservation_expires_at']);
            $table->index(['member_id', 'created_at']);
            $table->index('refund_cash_shift_id');
        });

        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('pending_payment', 'paid', 'preparing', 'ready_for_pickup', 'completed', 'cancelled', 'expired'))");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_method_check CHECK (payment_method IN ('wallet', 'qris', 'pay_at_store'))");
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_check CHECK (total > 0)');

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            // Snapshot saat checkout: harga pesanan tidak berubah walau harga produk berubah.
            $table->string('sku', 50);
            $table->string('name');
            $table->string('unit_name', 50);
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('unit_cost');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('total');

            $table->unique(['order_id', 'product_id']);
            // Menjumlah reservasi aktif per produk.
            $table->index(['product_id', 'order_id']);
        });

        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_total_check CHECK (total = quantity * unit_price)');

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'id']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedBigInteger('cash_shift_id')->nullable()->change();
            $table->foreignId('order_id')->nullable()->unique()->after('member_id')->constrained()->restrictOnDelete();
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            // Tagihan untuk pesanan bayar di toko: hanya anggota pemesan yang boleh menyetujui.
            $table->foreignId('order_id')->nullable()->after('amount')->constrained()->restrictOnDelete();
        });

        // Hanya penjualan pesanan online yang dibayar sebelum diserahkan yang tidak punya shift.
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_shift_check CHECK (cash_shift_id IS NOT NULL OR source = 'online')");
    }

    public function down(): void
    {
        Schema::table('pos_bills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
        });
        DB::statement('ALTER TABLE sales DROP CHECK sales_shift_check');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
            $table->unsignedBigInteger('cash_shift_id')->nullable(false)->change();
        });
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
