<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained()->restrictOnDelete();
            // Cache dari wallet_transactions; bertanda agar CHECK tidak memakai aritmetika unsigned.
            $table->bigInteger('balance')->default(0);
            $table->string('pin_hash')->nullable();
            $table->unsignedTinyInteger('pin_failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('pin_set_at')->nullable();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_balance_check CHECK (balance >= 0)');

        // Setiap anggota yang sudah ada mendapat dompet kosong.
        DB::statement('INSERT INTO wallets (member_id, balance, created_at, updated_at) SELECT id, 0, NOW(), NOW() FROM members');

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->nullableMorphs('reference');
            $table->string('description')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // Saldo awal hanya sekali per dompet.
            $table->unsignedBigInteger('opening_wallet_id')->nullable()->storedAs("(CASE WHEN type = 'opening_balance' THEN wallet_id END)");
            $table->unique('opening_wallet_id');
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['wallet_id', 'created_at']);
            $table->index(['type', 'created_at']);
        });

        DB::statement("ALTER TABLE wallet_transactions ADD CONSTRAINT wallet_transactions_type_check CHECK (type IN ('opening_balance', 'topup_salary', 'purchase', 'refund', 'adjustment'))");
        DB::statement('ALTER TABLE wallet_transactions ADD CONSTRAINT wallet_transactions_amount_check CHECK (amount <> 0 AND balance_after >= 0)');

        Schema::create('wallet_pay_tokens', function (Blueprint $table) {
            $table->id();
            $table->char('code', 12)->unique();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('active');
            $table->timestamp('expires_at');
            $table->foreignId('claimed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('claim_expires_at')->nullable();
            $table->unsignedBigInteger('claimed_amount')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
        });

        DB::statement("ALTER TABLE wallet_pay_tokens ADD CONSTRAINT wallet_pay_tokens_status_check CHECK (status IN ('active', 'claimed', 'used', 'cancelled'))");

        Schema::create('pos_bills', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamp('expires_at');
            $table->string('status', 12)->default('waiting');
            $table->foreignId('member_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('wallet_amount')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('authorization_expires_at')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['cashier_id', 'status']);
        });

        DB::statement("ALTER TABLE pos_bills ADD CONSTRAINT pos_bills_status_check CHECK (status IN ('waiting', 'authorized', 'completed', 'cancelled'))");
        DB::statement('ALTER TABLE pos_bills ADD CONSTRAINT pos_bills_amount_check CHECK (amount > 0)');

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->foreignId('wallet_pay_token_id')->nullable()->after('reference')->constrained()->restrictOnDelete();
            $table->foreignId('pos_bill_id')->nullable()->after('wallet_pay_token_id')->constrained()->restrictOnDelete();
        });

        Schema::table('sale_reversals', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_refunded')->default(0)->after('cash_refunded');
        });

        Schema::table('import_batches', function (Blueprint $table) {
            // Impor saldo awal: total baris valid dan total kontrol dari sistem lama.
            $table->unsignedBigInteger('total_amount')->nullable()->after('invalid_rows');
            $table->unsignedBigInteger('control_total')->nullable()->after('total_amount');
        });
    }

    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn(['total_amount', 'control_total']);
        });
        Schema::table('sale_reversals', function (Blueprint $table) {
            $table->dropColumn('wallet_refunded');
        });
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_bill_id');
            $table->dropConstrainedForeignId('wallet_pay_token_id');
        });
        Schema::dropIfExists('pos_bills');
        Schema::dropIfExists('wallet_pay_tokens');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallets');
    }
};
