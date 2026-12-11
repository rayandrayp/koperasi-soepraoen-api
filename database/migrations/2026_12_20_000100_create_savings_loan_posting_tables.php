<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Potong gaji simpan pinjam per periode: daftar potongan (snapshot) → realisasi dari bagian keuangan
 * → rekonsiliasi per anggota → posting sekali per periode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_loan_postings', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7);
            $table->string('status', 12);
            // Daftar potongan yang dikirim ke bagian keuangan.
            $table->unsignedInteger('member_count');
            $table->unsignedInteger('installment_count');
            $table->unsignedBigInteger('wajib_total');
            $table->unsignedBigInteger('installment_total');
            // Realisasi dan hasil rekonsiliasi; kosong sampai berkas diunggah.
            $table->string('original_filename')->nullable();
            $table->char('file_hash', 64)->nullable();
            $table->unsignedBigInteger('realization_total')->nullable();
            $table->unsignedBigInteger('posted_wajib')->nullable();
            $table->unsignedBigInteger('posted_installments')->nullable();
            $table->unsignedBigInteger('unallocated_total')->nullable();
            $table->unsignedInteger('failed_member_count')->nullable();
            $table->unsignedInteger('issue_count')->nullable();
            $table->unsignedBigInteger('control_total')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            // Satu posting per periode, dan paling banyak satu daftar yang sedang diproses per periode.
            $table->char('posted_period', 7)->nullable()->storedAs("(CASE WHEN status = 'posted' THEN period END)");
            $table->char('open_period', 7)->nullable()->storedAs("(CASE WHEN status IN ('draft', 'reconciled') THEN period END)");
            $table->unique('posted_period');
            $table->unique('open_period');
            $table->index(['period', 'status']);
        });

        DB::statement("ALTER TABLE savings_loan_postings ADD CONSTRAINT savings_loan_postings_status_check CHECK (status IN ('draft', 'reconciled', 'posted', 'cancelled'))");
        DB::statement("ALTER TABLE savings_loan_postings ADD CONSTRAINT savings_loan_postings_period_check CHECK (period REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$')");

        Schema::create('savings_loan_posting_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_loan_posting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('wajib_amount');
            $table->unsignedBigInteger('installment_amount');
            $table->unsignedBigInteger('total_amount');
            // Hasil rekonsiliasi.
            $table->string('status', 10)->nullable();
            $table->unsignedBigInteger('deducted')->nullable();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('wajib_posted')->default(0);
            $table->unsignedBigInteger('installments_posted')->default(0);
            $table->unsignedBigInteger('unallocated')->default(0);
            $table->foreignId('savings_transaction_id')->nullable()->constrained()->restrictOnDelete();

            $table->unique(['savings_loan_posting_id', 'member_id'], 'slp_items_posting_member_unique');
        });

        DB::statement("ALTER TABLE savings_loan_posting_items ADD CONSTRAINT savings_loan_posting_items_status_check CHECK (status IS NULL OR status IN ('full', 'partial', 'failed', 'missing', 'mismatch'))");

        Schema::create('savings_loan_posting_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_loan_posting_item_id')->constrained(indexName: 'slp_installments_item_foreign')->cascadeOnDelete();
            $table->foreignId('loan_installment_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('outcome', 10)->nullable();
            $table->string('failure_reason')->nullable();
            $table->foreignId('loan_payment_id')->nullable()->constrained()->restrictOnDelete();

            $table->unique(['savings_loan_posting_item_id', 'loan_installment_id'], 'slp_installments_item_installment_unique');
        });

        DB::statement("ALTER TABLE savings_loan_posting_installments ADD CONSTRAINT savings_loan_posting_installments_outcome_check CHECK (outcome IS NULL OR outcome IN ('paid', 'failed', 'skipped'))");

        Schema::create('savings_loan_posting_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_loan_posting_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('member_number', 30);
            $table->string('name')->nullable();
            $table->string('raw_amount', 50);
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('issue', 20);
            $table->string('note')->nullable();

            $table->unique(['savings_loan_posting_id', 'row_number'], 'slp_issues_posting_row_unique');
        });

        DB::statement("ALTER TABLE savings_loan_posting_issues ADD CONSTRAINT savings_loan_posting_issues_issue_check CHECK (issue IN ('unknown_member', 'duplicate', 'period_mismatch', 'invalid_amount'))");

        Schema::table('loan_installments', function (Blueprint $table) {
            // Alasan gagal potong dari realisasi bagian keuangan (angsuran menjadi tunggakan).
            $table->string('deduction_failure')->nullable()->after('loan_payment_id');
        });

        DB::statement('ALTER TABLE loan_payments DROP CHECK loan_payments_type_check');
        DB::statement("ALTER TABLE loan_payments ADD CONSTRAINT loan_payments_type_check CHECK (type IN ('cash_installment', 'early_payoff', 'migration', 'payroll_deduction'))");
    }

    public function down(): void
    {
        // Pembayaran potong gaji yang sudah tercatat adalah ledger dan tidak dihapus; bila ada, tipenya tetap diizinkan.
        $types = "'cash_installment', 'early_payoff', 'migration'".(DB::table('loan_payments')->where('type', 'payroll_deduction')->exists() ? ", 'payroll_deduction'" : '');
        DB::statement('ALTER TABLE loan_payments DROP CHECK loan_payments_type_check');
        DB::statement("ALTER TABLE loan_payments ADD CONSTRAINT loan_payments_type_check CHECK (type IN ({$types}))");

        Schema::table('loan_installments', function (Blueprint $table) {
            $table->dropColumn('deduction_failure');
        });

        Schema::dropIfExists('savings_loan_posting_issues');
        Schema::dropIfExists('savings_loan_posting_installments');
        Schema::dropIfExists('savings_loan_posting_items');
        Schema::dropIfExists('savings_loan_postings');
    }
};
