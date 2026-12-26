<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tv_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('pairing_code', 12)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->boolean('is_revoked')->default(false);
            $table->string('app_version', 32)->nullable();
            $table->string('current_page', 64)->nullable();
            $table->timestamp('online_since')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->foreignId('paired_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_revoked', 'last_seen_at'], 'tv_devices_active_seen_idx');
            $table->index('branch_id', 'tv_devices_branch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tv_devices');
    }
};
