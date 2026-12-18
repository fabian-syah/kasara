<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('distributors', 'report_category')) {
            Schema::table('distributors', function (Blueprint $table) {
                $table->string('report_category', 50)->nullable()->after('name')->index();
            });
        }

        // Backfill existing hardcoded distributor IDs so historical reports remain 100% identical
        $legacyMap = [
            6 => 'apple_lux',
            7 => 'hp',
            8 => 'hp',
            9 => 'hp',
            10 => 'accessories',
            11 => 'apply',
            13 => 'debs',
            14 => 'arcis',
            15 => 'dokter_pstore',
            16 => 'laptop',
            17 => 'tv',
            18 => 'sim_card',
            19 => 'jaringan',
            20 => 'jasa',
            21 => 'inventaris_toko',
            22 => 'pspatu',
            23 => 'psshion',
            24 => 'icloud',
        ];

        foreach ($legacyMap as $id => $category) {
            DB::table('distributors')
                ->where('id', $id)
                ->whereNull('report_category')
                ->update(['report_category' => $category]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('distributors', 'report_category')) {
            Schema::table('distributors', function (Blueprint $table) {
                $table->dropIndex(['report_category']);
                $table->dropColumn('report_category');
            });
        }
    }
};
