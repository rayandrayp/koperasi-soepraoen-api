<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('name', 100)->primary();
            $table->unsignedBigInteger('value');
        });

        // Baris dibuat di sini, bukan saat pertama dipakai: membuatnya di dalam transaksi yang
        // berebut kunci memicu deadlock MySQL (terbukti di MemberNumberConcurrencyTest).
        DB::table('sequences')->insert(['name' => 'member_number', 'value' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
