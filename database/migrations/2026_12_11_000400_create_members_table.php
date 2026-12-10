<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('member_number', 20)->unique();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->foreignId('work_unit_id')->constrained()->restrictOnDelete();
            $table->string('phone', 20)->nullable();
            $table->string('status', 20)->default('active');
            $table->date('joined_at');
            $table->unsignedBigInteger('salary_deduction_amount')->default(0);
            $table->timestamps();

            $table->index('name');
            $table->index(['status', 'work_unit_id']);
        });

        DB::statement("ALTER TABLE members ADD CONSTRAINT members_status_check CHECK (status IN ('active', 'inactive'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('members');
    }
};
