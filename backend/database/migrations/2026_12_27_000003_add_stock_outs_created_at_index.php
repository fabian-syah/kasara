<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PostgreSQL requires CREATE INDEX CONCURRENTLY to run outside a transaction.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('stock_outs')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_stock_outs_deleted_created_at ON stock_outs (deleted_at, created_at)'
            );
            return;
        }

        Schema::table('stock_outs', function (Blueprint $table) {
            $table->index(['deleted_at', 'created_at'], 'idx_stock_outs_deleted_created_at');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('stock_outs')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_stock_outs_deleted_created_at');
            return;
        }

        Schema::table('stock_outs', function (Blueprint $table) {
            $table->dropIndex('idx_stock_outs_deleted_created_at');
        });
    }
};
