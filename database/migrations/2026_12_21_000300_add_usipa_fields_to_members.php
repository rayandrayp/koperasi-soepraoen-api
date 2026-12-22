<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ranks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('deduction_amount')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('satkers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('members', function (Blueprint $table) {
            $table->string('usipa_customer_id', 30)->nullable()->unique()->after('member_number');
            $table->foreignId('rank_id')->nullable()->after('name')->constrained()->restrictOnDelete();
            $table->foreignId('satker_id')->nullable()->after('work_unit_id')->constrained()->restrictOnDelete();
            $table->string('membership_status', 20)->default('active')->after('status');

            $table->index('membership_status');
        });

        DB::statement("ALTER TABLE members ADD CONSTRAINT members_membership_status_check CHECK (membership_status IN ('active', 'mutation', 'retired', 'deceased'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE members DROP CHECK members_membership_status_check');

        Schema::table('members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rank_id');
            $table->dropConstrainedForeignId('satker_id');
            $table->dropUnique(['usipa_customer_id']);
            $table->dropIndex(['membership_status']);
            $table->dropColumn(['usipa_customer_id', 'membership_status']);
        });

        Schema::dropIfExists('satkers');
        Schema::dropIfExists('ranks');
    }
};
