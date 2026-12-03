<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('master_colors')) {
            Schema::create('master_colors', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100)->unique();
                $table->timestamps();
            });

            $now = now();
            $defaultColors = [
                'hitam', 'putih', 'merah', 'biru', 'hijau', 'kuning', 'ungu', 'pink',
                'abu-abu', 'silver', 'gold', 'rose gold', 'oren', 'cokelat', 'cream',
                'midnight', 'starlight', 'graphite', 'space black', 'space gray',
                'pacific blue', 'sierra blue', 'alpine green', 'deep purple',
                'natural titanium', 'black titanium', 'white titanium', 'desert titanium', 'blue titanium',
                'ultramarine', 'teal', 'lavender', 'mint', 'coral',
                'phantom black', 'icy blue', 'awesome navy', 'awesome iceblue', 'awesome lilac', 'awesome lemon',
                'titanium gray', 'titanium black', 'titanium violet', 'titanium yellow',
            ];

            $rows = array_map(fn($name) => [
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ], $defaultColors);

            DB::table('master_colors')->insertOrIgnore($rows);
        }

        if (Schema::hasTable('product_colors')) {
            // Normalize existing colors to lowercase & remove duplicates across old condition/ram/storage columns
            $seen = [];
            $existingRows = DB::table('product_colors')->orderBy('id')->get(['id', 'product_type_id', 'color']);
            foreach ($existingRows as $row) {
                $normalized = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $row->color)), 'UTF-8');
                $key = $row->product_type_id . '|' . $normalized;
                if ($normalized === '' || isset($seen[$key])) {
                    DB::table('product_colors')->where('id', $row->id)->delete();
                } else {
                    $seen[$key] = true;
                    if ($row->color !== $normalized) {
                        DB::table('product_colors')->where('id', $row->id)->update(['color' => $normalized]);
                    }
                }
            }

            // Drop old composite index safely across PostgreSQL/MySQL/SQLite
            try {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('DROP INDEX IF EXISTS colors_type_cond_cap_idx');
                } else {
                    Schema::table('product_colors', function (Blueprint $table) {
                        $table->dropIndex('colors_type_cond_cap_idx');
                    });
                }
            } catch (\Throwable $e) {
                // Ignore if index was already removed
            }

            $columnsToDrop = array_values(array_filter(
                ['condition', 'ram', 'storage'],
                fn($col) => Schema::hasColumn('product_colors', $col)
            ));

            if (!empty($columnsToDrop)) {
                Schema::table('product_colors', function (Blueprint $table) use ($columnsToDrop) {
                    $table->dropColumn($columnsToDrop);
                });
            }

            try {
                Schema::table('product_colors', function (Blueprint $table) {
                    $table->unique(['product_type_id', 'color'], 'product_colors_type_color_unique');
                });
            } catch (\Throwable $e) {
                // Ignore if unique index already exists
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('product_colors')) {
            try {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('DROP INDEX IF EXISTS product_colors_type_color_unique');
                } else {
                    Schema::table('product_colors', function (Blueprint $table) {
                        $table->dropUnique('product_colors_type_color_unique');
                    });
                }
            } catch (\Throwable $e) {
                // Ignore
            }

            Schema::table('product_colors', function (Blueprint $table) {
                if (!Schema::hasColumn('product_colors', 'condition')) {
                    $table->string('condition', 30)->default('new')->after('product_type_id');
                }
                if (!Schema::hasColumn('product_colors', 'ram')) {
                    $table->string('ram', 50)->nullable()->after('condition');
                }
                if (!Schema::hasColumn('product_colors', 'storage')) {
                    $table->string('storage', 50)->nullable()->after('ram');
                }
            });
        }

        Schema::dropIfExists('master_colors');
    }
};
