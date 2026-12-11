<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_topup_batches', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7);
            // Batch susulan wajib berlabel; batch utama tanpa label.
            $table->string('label', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('original_filename');
            $table->char('file_hash', 64);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedBigInteger('total_credit')->default(0);
            $table->unsignedBigInteger('total_invalid_amount')->default(0);
            $table->unsignedBigInteger('funds_received')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            // Satu batch utama terkonfirmasi per periode (periode terkunci).
            $table->char('main_confirmed_period', 7)->nullable()
                ->storedAs("(CASE WHEN status = 'confirmed' AND label IS NULL THEN period END)");
            $table->timestamps();

            $table->unique('main_confirmed_period');
            $table->index(['period', 'status']);
        });

        DB::statement("ALTER TABLE salary_topup_batches ADD CONSTRAINT salary_topup_batches_status_check CHECK (status IN ('draft', 'confirmed', 'cancelled'))");
        DB::statement("ALTER TABLE salary_topup_batches ADD CONSTRAINT salary_topup_batches_period_check CHECK (period REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$')");
        DB::statement("ALTER TABLE salary_topup_batches ADD CONSTRAINT salary_topup_batches_funds_check CHECK (status <> 'confirmed' OR (funds_received IS NOT NULL AND funds_received >= total_credit))");

        Schema::create('salary_topup_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_topup_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->json('raw');
            $table->foreignId('member_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount')->nullable();
            $table->boolean('is_valid');
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            // Diisi saat dikredit: satu anggota hanya sekali menerima top-up per periode.
            $table->char('credited_period', 7)->nullable();
            $table->foreignId('wallet_transaction_id')->nullable()->unique()->constrained()->restrictOnDelete();

            $table->unique(['salary_topup_batch_id', 'row_number']);
            $table->unique(['credited_period', 'member_id']);
            $table->index(['salary_topup_batch_id', 'is_valid']);
            $table->index(['member_id', 'credited_period']);
        });

        DB::statement('ALTER TABLE salary_topup_items ADD CONSTRAINT salary_topup_items_amount_check CHECK (is_valid = 0 OR (amount > 0 AND member_id IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_topup_items');
        Schema::dropIfExists('salary_topup_batches');
    }
};
