<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('open');
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('opening_cash');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            // Bisa negatif secara teori (retur tunai melebihi kas), maka bertanda.
            $table->bigInteger('expected_cash')->nullable();
            // Bertanda agar CHECK selisih tidak memakai aritmetika unsigned; nilai negatif ditolak CHECK.
            $table->bigInteger('counted_cash')->nullable();
            $table->bigInteger('cash_difference')->nullable();
            $table->string('closing_note', 500)->nullable();
            $table->timestamps();

            // Terisi hanya saat shift terbuka: unik = maksimal satu shift terbuka per pengguna.
            $table->unsignedBigInteger('open_user_id')->nullable()->storedAs("(CASE WHEN status = 'open' THEN user_id END)");
            $table->unique('open_user_id');
            $table->index(['user_id', 'opened_at']);
        });

        DB::statement("ALTER TABLE cash_shifts ADD CONSTRAINT cash_shifts_status_check CHECK (status IN ('open', 'closed'))");
        DB::statement("ALTER TABLE cash_shifts ADD CONSTRAINT cash_shifts_closed_check CHECK (status = 'open' OR (counted_cash >= 0 AND closed_at IS NOT NULL AND expected_cash IS NOT NULL AND counted_cash IS NOT NULL AND cash_difference = counted_cash - expected_cash))");

        Schema::create('held_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_shift_id')->constrained()->restrictOnDelete();
            $table->string('label', 50)->nullable();
            $table->json('items');
            $table->string('discount_type', 10)->nullable();
            $table->unsignedBigInteger('discount_value')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_carts');
        Schema::dropIfExists('cash_shifts');
    }
};
