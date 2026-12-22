<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kredit belanja masuk potong gaji (KB2): ledger pembayaran kredit, angsuran kredit di daftar potongan
 * simpan pinjam, dan tunggakan kredit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_credit_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_credit_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->unsignedBigInteger('principal');
            $table->unsignedBigInteger('service');
            $table->string('description');
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('savings_loan_posting_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'idempotency_key'], 'scp_user_key_unique');
        });

        Schema::table('store_credits', function (Blueprint $table) {
            $table->unsignedBigInteger('principal_paid')->default(0)->after('total_service');
            $table->timestamp('paid_off_at')->nullable()->after('cancelled_at');
        });

        Schema::table('store_credit_installments', function (Blueprint $table) {
            $table->foreignId('store_credit_payment_id')->nullable()->after('paid_at')->constrained()->restrictOnDelete();
            $table->string('deduction_failure')->nullable()->after('store_credit_payment_id');
        });

        Schema::table('savings_loan_postings', function (Blueprint $table) {
            $table->unsignedInteger('credit_installment_count')->default(0)->after('installment_total');
            $table->unsignedBigInteger('credit_total')->default(0)->after('credit_installment_count');
            $table->unsignedBigInteger('posted_credits')->nullable()->after('posted_installments');
        });

        Schema::table('savings_loan_posting_items', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_amount')->default(0)->after('installment_amount');
            $table->unsignedBigInteger('credits_posted')->default(0)->after('installments_posted');
        });

        Schema::create('savings_loan_posting_credit_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_loan_posting_item_id')->constrained(indexName: 'slp_credit_installments_item_foreign')->cascadeOnDelete();
            $table->foreignId('store_credit_installment_id')->constrained(indexName: 'slp_credit_installments_installment_foreign')->restrictOnDelete();
            $table->foreignId('store_credit_id')->constrained(indexName: 'slp_credit_installments_credit_foreign')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('outcome', 10)->nullable();
            $table->string('failure_reason')->nullable();
            $table->foreignId('store_credit_payment_id')->nullable()->constrained(indexName: 'slp_credit_installments_payment_foreign')->restrictOnDelete();

            $table->unique(['savings_loan_posting_item_id', 'store_credit_installment_id'], 'slp_credit_installments_item_installment_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_loan_posting_credit_installments');

        Schema::table('savings_loan_posting_items', function (Blueprint $table) {
            $table->dropColumn(['credit_amount', 'credits_posted']);
        });

        Schema::table('savings_loan_postings', function (Blueprint $table) {
            $table->dropColumn(['credit_installment_count', 'credit_total', 'posted_credits']);
        });

        Schema::table('store_credit_installments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_credit_payment_id');
            $table->dropColumn('deduction_failure');
        });

        Schema::table('store_credits', function (Blueprint $table) {
            $table->dropColumn(['principal_paid', 'paid_off_at']);
        });

        Schema::dropIfExists('store_credit_payments');
    }
};
