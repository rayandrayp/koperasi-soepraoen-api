<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kredit belanja potong gaji (KB1): limit per pangkat/anggota, kredit per penjualan, jadwal angsuran,
 * dan persetujuan kredit lewat QR tagihan bertipe `credit`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ranks', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_limit')->nullable()->after('deduction_amount');
        });

        Schema::table('members', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_limit')->nullable()->after('salary_deduction_amount');
        });

        Schema::table('pos_bills', function (Blueprint $table) {
            $table->string('type', 10)->default('wallet')->after('code');
            $table->unsignedBigInteger('credit_amount')->nullable()->after('wallet_amount');
            $table->unsignedSmallInteger('credit_tenor')->nullable()->after('credit_amount');
        });

        Schema::create('store_credits', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedSmallInteger('tenor');
            $table->unsignedInteger('service_rate_bp');
            $table->unsignedBigInteger('total_service');
            $table->string('status', 12);
            $table->foreignId('sale_reversal_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('store_credit_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_credit_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->char('period', 7);
            $table->unsignedBigInteger('principal');
            $table->unsignedBigInteger('service');
            $table->timestamp('paid_at')->nullable();

            $table->unique(['store_credit_id', 'number']);
            $table->index(['period', 'paid_at']);
        });

        Schema::table('sale_reversals', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_cancelled')->default(0)->after('wallet_refunded');
        });

        DB::statement('ALTER TABLE sale_payments DROP CHECK sale_payments_method_check');
        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_method_check CHECK (method IN ('cash', 'wallet', 'qris', 'credit'))");
        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_credit_check CHECK (method <> 'credit' OR pos_bill_id IS NOT NULL)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sale_payments DROP CHECK sale_payments_credit_check');
        DB::statement('ALTER TABLE sale_payments DROP CHECK sale_payments_method_check');
        DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_method_check CHECK (method IN ('cash', 'wallet', 'qris'))");

        Schema::table('sale_reversals', function (Blueprint $table) {
            $table->dropColumn('credit_cancelled');
        });
        Schema::dropIfExists('store_credit_installments');
        Schema::dropIfExists('store_credits');
        Schema::table('pos_bills', function (Blueprint $table) {
            $table->dropColumn(['type', 'credit_amount', 'credit_tenor']);
        });
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
        Schema::table('ranks', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
    }
};
