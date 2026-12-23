<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Urutan sinkron bertahap API bridging `GET /store/credits` (updated_at, id) dan `GET /store/credit-payments` (created_at, id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_credits', function (Blueprint $table) {
            $table->index(['updated_at', 'id']);
        });
        Schema::table('store_credit_payments', function (Blueprint $table) {
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('store_credit_payments', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'id']);
        });
        Schema::table('store_credits', function (Blueprint $table) {
            $table->dropIndex(['updated_at', 'id']);
        });
    }
};
