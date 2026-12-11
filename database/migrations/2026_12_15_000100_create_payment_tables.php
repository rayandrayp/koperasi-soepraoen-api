<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            // ID transaksi yang dikirim ke gateway (unik di sisi gateway).
            $table->string('order_id', 50)->unique();
            $table->string('provider', 20);
            // Pihak yang dibayar: shift kasir (M5), pesanan online (M6).
            $table->morphs('payable');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('status', 10)->default('pending');
            $table->string('gateway_reference', 100)->nullable();
            $table->string('gateway_status', 30)->nullable();
            $table->text('qr_string')->nullable();
            $table->string('qr_url', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->foreignId('sale_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->json('raw_response')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'expires_at']);
        });

        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check CHECK (status IN ('pending', 'paid', 'expired', 'cancelled', 'failed'))");
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_sale_check CHECK (sale_id IS NULL OR status = 'paid')");

        // Setiap notifikasi gateway disimpan apa adanya (hanya ditambah), termasuk yang signaturenya salah.
        Schema::create('payment_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->string('order_id', 100)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('signature_valid');
            $table->string('transaction_status', 30)->nullable();
            $table->string('result', 30);
            $table->json('payload');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_id');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->foreignId('payment_id')->nullable()->unique()->after('pos_bill_id')->constrained()->restrictOnDelete();
        });

        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_qris_check CHECK (method <> 'qris' OR payment_id IS NOT NULL)");

        Schema::table('sale_reversals', function (Blueprint $table) {
            // Porsi QRIS yang dikembalikan tunai dari kas shift pemroses.
            $table->unsignedBigInteger('qris_refunded_cash')->default(0)->after('wallet_refunded');
        });
    }

    public function down(): void
    {
        Schema::table('sale_reversals', function (Blueprint $table) {
            $table->dropColumn('qris_refunded_cash');
        });
        DB::statement('ALTER TABLE sale_payments DROP CHECK sale_payments_qris_check');
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_id');
        });
        Schema::dropIfExists('payment_notifications');
        Schema::dropIfExists('payments');
    }
};
