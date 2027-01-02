<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('tv_pairing_sessions')) {
            Schema::create('tv_pairing_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('device_uuid', 64)->index();
                $table->string('platform', 20)->default('flutter');
                $table->string('app_version', 32)->nullable();
                $table->string('pairing_code', 12)->unique();
                $table->string('pairing_secret_hash', 64);
                $table->timestamp('expires_at')->index();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('assigned_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->text('pending_token_encrypted')->nullable();
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tv_download_tokens')) {
            Schema::create('tv_download_tokens', function (Blueprint $table) {
                $table->id();
                $table->string('code', 16)->unique();
                $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
                $table->timestamp('expires_at')->index();
                $table->unsignedInteger('download_count')->default(0);
                $table->timestamp('last_downloaded_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tv_download_logs')) {
            Schema::create('tv_download_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('short_code', 16)->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamp('downloaded_at');
                $table->timestamps();
            });
        }

        // Backfill missing platform values on existing tv_devices rows
        if (Schema::hasTable('tv_devices') && Schema::hasColumn('tv_devices', 'platform')) {
            DB::table('tv_devices')
                ->whereNull('platform')
                ->orWhere('platform', '')
                ->update([
                    'platform' => DB::raw("CASE WHEN paired_by IS NOT NULL THEN 'web' ELSE 'flutter' END"),
                ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tv_download_logs');
        Schema::dropIfExists('tv_download_tokens');
        Schema::dropIfExists('tv_pairing_sessions');
    }
};
