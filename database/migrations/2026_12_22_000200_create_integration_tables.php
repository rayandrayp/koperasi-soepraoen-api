<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('environment_note', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->json('allowed_ips');
            $table->timestamp('last_used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('integration_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_client_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('method', 10);
            $table->string('path', 255);
            $table->json('query')->nullable();
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('rows')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('ip', 45);
            $table->string('request_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['integration_client_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_access_logs');
        Schema::dropIfExists('integration_clients');
    }
};
