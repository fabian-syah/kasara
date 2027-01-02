<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tv_devices', function (Blueprint $table) {
            $table->string('device_uuid', 64)->nullable()->unique()->after('id');
            $table->string('platform', 20)->nullable()->after('app_version');
        });
    }

    public function down(): void
    {
        Schema::table('tv_devices', function (Blueprint $table) {
            $table->dropColumn(['device_uuid', 'platform']);
        });
    }
};
