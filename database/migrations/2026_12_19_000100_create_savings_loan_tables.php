<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Simpan pinjam: terpisah total dari saldo belanja (wallets). Simpanan dan pembayaran pinjaman
 * memakai ledger yang hanya boleh ditambah; kolom saldo/terbayar hanya cache.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained()->restrictOnDelete();
            // Cache per jenis simpanan dari savings_transactions.
            $table->bigInteger('balance_pokok')->default(0);
            $table->bigInteger('balance_wajib')->default(0);
            $table->bigInteger('balance_sukarela')->default(0);
            $table->timestamps();
        });

        DB::statement('ALTER TABLE savings_accounts ADD CONSTRAINT savings_accounts_balance_check CHECK (balance_pokok >= 0 AND balance_wajib >= 0 AND balance_sukarela >= 0)');
        DB::statement('INSERT INTO savings_accounts (member_id, created_at, updated_at) SELECT id, NOW(), NOW() FROM members');

        Schema::create('savings_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_account_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->string('type', 20);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->nullableMorphs('reference');
            $table->string('description')->nullable();
            $table->foreignId('reversed_transaction_id')->nullable()->unique()->constrained('savings_transactions')->restrictOnDelete();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // Saldo awal migrasi hanya sekali per rekening dan jenis.
            $table->unsignedBigInteger('opening_account_id')->nullable()->storedAs("(CASE WHEN type = 'opening_balance' THEN savings_account_id END)");
            $table->unique(['opening_account_id', 'kind']);
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['savings_account_id', 'created_at']);
        });

        DB::statement("ALTER TABLE savings_transactions ADD CONSTRAINT savings_transactions_kind_check CHECK (kind IN ('pokok', 'wajib', 'sukarela'))");
        DB::statement("ALTER TABLE savings_transactions ADD CONSTRAINT savings_transactions_type_check CHECK (type IN ('opening_balance', 'deposit', 'reversal'))");
        DB::statement("ALTER TABLE savings_transactions ADD CONSTRAINT savings_transactions_amount_check CHECK (balance_after >= 0 AND ((type = 'reversal' AND amount < 0) OR (type <> 'reversal' AND amount > 0)))");

        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedSmallInteger('tenor');
            // Bunga flat per bulan dalam basis poin (100 = 1%), disalin dari aturan saat pengajuan.
            $table->unsignedInteger('interest_rate_bp');
            $table->unsignedBigInteger('admin_fee');
            $table->string('purpose');
            $table->string('status', 12);
            // Cache dari loan_payments.
            $table->unsignedBigInteger('principal_paid')->default(0);
            $table->unsignedBigInteger('interest_paid')->default(0);
            $table->timestamp('submitted_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->string('disbursement_method', 10)->nullable();
            $table->string('disbursement_reference', 100)->nullable();
            $table->timestamp('disbursed_at')->nullable();
            $table->timestamp('paid_off_at')->nullable();
            // Pinjaman berjalan yang dipindahkan dari sistem lama.
            $table->foreignId('import_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('legacy_number', 50)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();

            // Satu anggota hanya boleh punya satu pengajuan atau pinjaman berjalan.
            $table->unsignedBigInteger('open_member_id')->nullable()->storedAs("(CASE WHEN status IN ('submitted', 'active') THEN member_id END)");
            $table->unique('open_member_id');
            $table->unique(['member_id', 'idempotency_key']);
            $table->index(['status', 'submitted_at']);
        });

        DB::statement("ALTER TABLE loans ADD CONSTRAINT loans_status_check CHECK (status IN ('submitted', 'active', 'paid_off', 'rejected'))");
        DB::statement("ALTER TABLE loans ADD CONSTRAINT loans_disbursement_method_check CHECK (disbursement_method IS NULL OR disbursement_method IN ('transfer', 'cash'))");
        DB::statement('ALTER TABLE loans ADD CONSTRAINT loans_amount_check CHECK (amount > 0 AND tenor > 0 AND principal_paid <= amount)');

        Schema::create('loan_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->unsignedBigInteger('principal');
            $table->unsignedBigInteger('interest');
            $table->string('description')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['loan_id', 'created_at']);
        });

        DB::statement("ALTER TABLE loan_payments ADD CONSTRAINT loan_payments_type_check CHECK (type IN ('cash_installment', 'early_payoff', 'migration'))");
        DB::statement('ALTER TABLE loan_payments ADD CONSTRAINT loan_payments_amount_check CHECK (principal + interest > 0)');

        Schema::create('loan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->char('period', 7);
            $table->unsignedBigInteger('principal');
            $table->unsignedBigInteger('interest');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('loan_payment_id')->nullable()->constrained()->restrictOnDelete();

            $table->unique(['loan_id', 'number']);
            $table->index(['period', 'paid_at']);
        });

        DB::statement("ALTER TABLE loan_installments ADD CONSTRAINT loan_installments_period_check CHECK (period REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$')");
        DB::statement('ALTER TABLE loan_installments ADD CONSTRAINT loan_installments_paid_check CHECK ((paid_at IS NULL) = (loan_payment_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_installments');
        Schema::dropIfExists('loan_payments');
        Schema::dropIfExists('loans');
        Schema::dropIfExists('savings_transactions');
        Schema::dropIfExists('savings_accounts');
    }
};
