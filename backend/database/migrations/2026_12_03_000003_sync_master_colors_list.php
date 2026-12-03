<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Ensure master_colors matches the updated standard color list even if the previous migration already ran.
     */
    public function up(): void
    {
        if (!Schema::hasTable('master_colors')) {
            return;
        }

        $legacyDefaults = [
            'abu-abu', 'oren', 'cream', 'midnight', 'starlight', 'graphite',
            'space black', 'space gray', 'pacific blue', 'sierra blue', 'alpine green',
            'deep purple', 'natural titanium', 'black titanium', 'white titanium',
            'desert titanium', 'blue titanium', 'ultramarine', 'teal', 'lavender',
            'mint', 'coral', 'phantom black', 'icy blue', 'awesome navy',
            'awesome iceblue', 'awesome lilac', 'awesome lemon', 'titanium gray',
            'titanium black', 'titanium violet', 'titanium yellow',
        ];

        DB::table('master_colors')->whereIn('name', $legacyDefaults)->delete();

        $now = now();
        $targetColors = [
            'hitam',
            'putih',
            'merah',
            'jingga',
            'kuning',
            'hijau',
            'biru',
            'nila',
            'ungu',
            'pink',
            'gold',
            'rose gold',
            'silver',
            'cokelat',
            'abu abu',
            'orange',
            'toska',
        ];

        $rows = array_map(fn($name) => [
            'name' => $name,
            'created_at' => $now,
            'updated_at' => $now,
        ], $targetColors);

        DB::table('master_colors')->insertOrIgnore($rows);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No destructive rollback to preserve user-added colors
    }
};
